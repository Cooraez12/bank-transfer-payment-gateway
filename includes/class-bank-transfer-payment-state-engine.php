<?php
if (!defined('ABSPATH')) exit;

require_once plugin_dir_path(__FILE__) . 'config.php';
require_once plugin_dir_path(__FILE__) . 'rt-bank-transfer-payment-gateway-utils.php';

/**
 * The order's payment state machine.
 *
 * States: pending (link open, nothing authorised), processing (the ACH debit
 * is in flight: customer authorised, money not settled -- WooCommerce
 * on-hold), success (funds settled -- processing/completed), failed,
 * cancelled, expired, returned (a settled debit the bank sent back --
 * WooCommerce "Payment returned").
 *
 * success is final for every source except a signed RT webhook, which alone
 * may move a paid order to returned (BK-01). A second settled payment on a
 * paid order is never applied; it is flagged for a refund (BK-04).
 */
class RTBTCH_State_Engine
{
    const LOCK_TTL  = 12;
    const EVENT_TTL = 86400;

    /** Event types whose payload came from an RT webhook verified with the merchant secret. */
    const SIGNED_EVENT_TYPES = ['webhook_update'];

    /* =========================================================
     * ENTRY POINT
     * ========================================================= */
    public static function handle_event($order_id, $event_type, $payload = [])
    {
        $order = wc_get_order($order_id);
        if (!$order || !is_a($order, 'WC_Order')) return false;

        if (!rtbtch_is_gateway_order($order)) {
            RTBTCH_Logger::warning('Rejected event: order payment method is not this gateway.', [
                'order_id' => $order_id,
            ]);
            return false;
        }

        $event_id = self::generate_event_id($event_type, $payload);

        if (in_array($event_type, ['api_update', 'webhook_update'], true) && self::is_duplicate_event($order_id, $event_id)) {
            return self::safe_response($order, 'duplicate_event_ignored', self::get_state($order));
        }

        global $wpdb;
        $lock_name = "rtbtch_lock_{$order_id}";
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $lock_acquired = (int) $wpdb->get_var($wpdb->prepare("SELECT GET_LOCK(%s, 5)", $lock_name));
        if ($lock_acquired !== 1) {
            return self::safe_response($order, 'locked_skip');
        }

        try {

            // Read the order again now that we hold the lock: another request
            // may have changed it while we were waiting (BANK-03).
            $fresh_order = wc_get_order($order_id);
            if ($fresh_order && is_a($fresh_order, 'WC_Order')) {
                $order = $fresh_order;
            }
            if (in_array($event_type, ['api_update', 'webhook_update'], true) && self::is_duplicate_event($order_id, $event_id)) {
                return self::safe_response($order, 'duplicate_event_ignored', self::get_state($order));
            }

            $current_state = self::normalize_state(self::get_state($order));
            $new_state     = self::normalize_state(self::resolve_state($payload));

            if (!$new_state) {
                return self::safe_response($order, 'no_state', $current_state);
            }

            $is_signed      = in_array($event_type, self::SIGNED_EVENT_TYPES, true);
            $can_transition = null;

            if ($current_state === 'success') {
                /*
                 * BK-01: RT reports a return / reversal of a SETTLED debit as
                 * "returned" (with the bank's R-code), and the request itself as
                 * "failed". Either word on a paid order, from a signed webhook
                 * only, moves the order out of processing. This is the one
                 * transition out of success; the map below never allows it.
                 */
                if ($is_signed && in_array($new_state, ['returned', 'failed'], true)) {
                    // The message must be about the payment that paid this
                    // order. A late "failed" or "returned" for an earlier
                    // link must not take a paid order out of fulfilment.
                    $event_token = (string) ($payload['payment_token'] ?? '');
                    $paid_token  = (string) $order->get_meta('_rtbtch_pay_id');
                    if ($event_token !== '' && $paid_token !== '' && !hash_equals($paid_token, $event_token)) {
                        self::note_superseded_link($order, $event_token, $new_state);
                        self::mark_event($order_id, $event_id);
                        return self::safe_response($order, 'superseded_link_ignored', 'success');
                    }
                    $new_state      = 'returned';
                    $can_transition = true;
                } elseif ($new_state === 'success') {
                    /*
                     * BK-04: a second settled payment for an order that is already
                     * paid (another link was created and paid while the first
                     * debit was in flight). The order stays paid once; the extra
                     * payment is flagged for a refund.
                     */
                    $token = (string) ($payload['payment_token'] ?? '');
                    $paid  = (string) $order->get_meta('_rtbtch_pay_id');
                    if ($token !== '' && $paid !== '' && !hash_equals($paid, $token)) {
                        self::flag_duplicate_payment($order, $token, $event_type);
                        self::mark_event($order_id, $event_id);
                        return self::safe_response($order, 'duplicate_payment_flagged', 'success');
                    }
                    return self::safe_response($order, 'final_success_locked', 'success');
                } else {
                    return self::safe_response($order, 'final_success_locked', 'success');
                }
            } elseif ($new_state === 'returned') {
                if (!$is_signed) {
                    // Only RT's signed message may record a return.
                    return self::safe_response($order, 'invalid_transition_blocked', $current_state);
                }

                /*
                 * RT says the bank sent this payment back, but this shop never
                 * saw it as paid (the "paid" message was missed, or the bank
                 * returned the debit before it settled). The message is true
                 * and signed, so it is accepted and recorded once. Answering
                 * "conflict" would make RT repeat it forever while the order
                 * sat waiting for money that is not coming.
                 */
                $token = (string) ($payload['payment_token'] ?? '');
                if (self::return_already_recorded($order, $token)) {
                    self::mark_event($order_id, $event_id);
                    return self::safe_response($order, 'return_already_recorded', self::get_state($order));
                }

                self::record_return_without_payment($order, $payload, $event_type);
                self::mark_event($order_id, $event_id);
                self::push_timeline_event($order, 'returned', $event_type, $payload);
                self::sync_order_notes($order);

                return self::safe_response($order, 'return_recorded', self::get_state($order));
            }

            /*
             * BANK-02: a shopper can be given a new payment link while an older
             * one is still open. "Failed", "cancelled" or "expired" for an
             * older link says nothing about the payment in progress on the
             * current link, so it must not fail the order or replace the
             * payment id being watched.
             */
            if (in_array($new_state, ['failed', 'cancelled', 'expired'], true)) {
                $token  = (string) ($payload['payment_token'] ?? '');
                $active = (string) $order->get_meta('_rtbtch_active_pay_id');
                if ($token !== '' && $active !== '' && !hash_equals($active, $token)) {
                    self::note_superseded_link($order, $token, $new_state);
                    self::mark_event($order_id, $event_id);
                    return self::safe_response($order, 'superseded_link_ignored', $current_state);
                }
            }

            if ($can_transition === null) {
                $can_transition = self::can_transition($current_state, $new_state);

                /**
                 * A verified successful payment must always be able to settle an order
                 * that is still waiting for money. The engine state can lag behind the
                 * backend (pending / on-hold / checkout-draft / processing / failed) or
                 * record a closed attempt (cancelled / expired) while the transfer still
                 * arrived afterwards. In every one of those cases the money is in the
                 * merchant account, so WooCommerce has to reflect it.
                 */
                if ($new_state === 'success') {
                    $can_transition = in_array(
                        $current_state,
                        ['pending', 'on-hold', 'checkout-draft', 'processing', 'failed', 'cancelled', 'expired'],
                        true
                    );
                }
            }

            if (!$can_transition) {
                RTBTCH_Logger::warning('Refused invalid order state transition.', [
                    'order_id' => $order_id,
                    'from'     => $current_state,
                    'to'       => $new_state,
                ]);

                return self::safe_response(
                    $order,
                    'invalid_transition_blocked',
                    $current_state
                );
            }

            self::apply($order, $new_state, $event_type, $payload);
            self::mark_event($order_id, $event_id);

            if ($new_state === 'failed') {

                $existing = self::timeline_has_state_for_token(
                    $order,
                    'failed',
                    $payload['payment_token'] ?? ''
                );

                if (!$existing) {
                    self::push_timeline_event(
                        $order,
                        $new_state,
                        $event_type,
                        $payload
                    );
                }

            } elseif ($new_state === 'pending' && $current_state === 'pending') {
                // Nothing happened; keep the timeline readable.
            } else {

                self::push_timeline_event(
                    $order,
                    $new_state,
                    $event_type,
                    $payload
                );
            }

            self::sync_order_notes($order);

            return self::safe_response($order, 'updated', $new_state);

        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock_name));
        }
    }

    private static function timeline_has_state_for_token($order, $state, $payment_token)
    {
        if (empty($payment_token)) {
            return false;
        }

        $timeline = self::get_timeline($order);

        foreach ($timeline as $event) {

            if (
                ($event['type'] ?? '') === $state &&
                ($event['payment_token'] ?? '') === $payment_token
            ) {
                return true;
            }
        }

        return false;
    }

    /* =========================================================
     * TIMELINE ENGINE (SOURCE OF TRUTH)
     * ========================================================= */
    private static function push_timeline_event($order, $state, $event_type, $payload)
    {
        $timeline = self::get_timeline($order);

        $timeline[] = [
            'type'          => $state,
            'event_type'    => $event_type,
            'time'          => current_time('mysql'),
            'payment_token' => $payload['payment_token'] ?? null,
        ];

        $order->update_meta_data('_rtbtch_timeline', $timeline);
        $order->save();
    }

    /* =========================================================
     * APPLY STATE (WooCommerce sync only)
     * ========================================================= */
    private static function apply($order, $state, $event_type, $payload)
    {
        if (self::get_state($order) === 'success' && $state !== 'returned') {
            return;
        }

        $order_id = $order->get_id();
        $payment_token = $payload['payment_token'] ?? '';

        // stable idempotency key (VERY IMPORTANT)
        $state_lock_key = md5($order_id . '|' . $state . '|' . $payment_token);

        $last_lock = $order->get_meta('_rtbtch_state_lock');

        // The lock only short-circuits a repeat of an event that already reached
        // WooCommerce. A 'success' lock on an order that is still unpaid means the
        // earlier attempt never completed (request died, status update failed), so
        // it must be allowed through again.
        if (
            $last_lock === $state_lock_key &&
            !($state === 'success' && $order->has_status(['pending', 'on-hold', 'failed', 'cancelled', 'checkout-draft']))
        ) {
            return;
        }

        $order->update_meta_data('_rtbtch_state_lock', $state_lock_key);

        $wc_status = match ($state) {
            'success'    => self::get_success_wc_status(),
            'processing' => 'on-hold',
            'failed'     => 'failed',
            'cancelled'  => 'cancelled',
            'expired'    => 'failed',
            'returned'   => RTBTCH_RETURNED_STATUS,
            default      => null
        };

        if ($wc_status) {
            if ($state === 'success') {
                self::complete_payment($order, $wc_status, $payment_token);
            } elseif ($state === 'processing') {
                /*
                 * BK-03: the customer authorised the debit and the bank accepted
                 * it. Done for the customer (founder, 1 Dec 2026); for the shop
                 * the money is still clearing. on-hold keeps the stock reserved
                 * and takes the order out of WooCommerce's unpaid-order
                 * cancellation and the customer's cancel link. RT moves it to
                 * paid when the transfer clears, or to failed if it comes back.
                 */
                if ($order->has_status(['pending', 'failed', 'cancelled', 'checkout-draft'])) {
                    $by = (string) ($payload['clearing_expected_by'] ?? '');
                    $by = preg_match('/^\d{4}-\d{2}-\d{2}$/', $by)
                        ? date_i18n(get_option('date_format'), strtotime($by . ' 12:00:00'))
                        : '';
                    $order->update_status(
                        'on-hold',
                        $by
                            /* translators: %s: date the bank transfer is expected to clear */
                            ? sprintf(__('Payment accepted, clearing. Expected by %s. The customer approved the bank transfer and is done. The order stays on hold and is marked paid automatically when the money clears. Do not ship yet.', 'rt-bank-transfer-checkout'), $by)
                            : __('Payment accepted, clearing (usually 1 to 5 business days). The customer approved the bank transfer and is done. The order stays on hold and is marked paid automatically when the money clears. Do not ship yet.', 'rt-bank-transfer-checkout')
                    );
                }
            } elseif ($state === 'returned') {
                self::apply_return($order, $payload);
            } else {
                $order->update_status($wc_status, '');
            }
        }

        $order->update_meta_data('_rtbtch_state', $state);
        $order->update_meta_data('_rtbtch_last_event', $event_type);
        $order->update_meta_data('_rtbtch_last_event_time', current_time('mysql'));

        if (!empty($payment_token) && $state !== 'returned') {
            $active = (string) $order->get_meta('_rtbtch_active_pay_id');
            if (in_array($state, ['success', 'processing'], true)) {
                // This is the payment that is actually moving: watch it.
                $order->update_meta_data('_rtbtch_pay_id', $payment_token);
                $order->update_meta_data('_rtbtch_active_pay_id', $payment_token);
            } elseif ($active === '' || hash_equals($active, (string) $payment_token)) {
                $order->update_meta_data('_rtbtch_pay_id', $payment_token);
            }
        }

        if ($state === 'success') {
            $order->update_meta_data('_rtbtch_payment_success', 'yes');
            $order->update_meta_data('_rtbtch_payment_finalized', true);
            $order->update_meta_data('_rtbtch_paid_amount', (float) $order->get_total());
        }

        $order->save();
    }

    /**
     * Mark the order paid.
     *
     * A settled payment always leaves On hold: RT shows it as successful, so
     * the order shows Processing/Completed too. That includes a TEST payment
     * (sandbox keys). Up to 1.0.4 a test payment on a site whose
     * WP_ENVIRONMENT_TYPE read "production" -- WordPress's default, so nearly
     * every test and staging shop -- was parked On hold for good (BK-18) and
     * a successful payment never showed as one. A test order is told apart
     * the way it is everywhere else instead: the TEST label in the orders
     * list, the notice on the order screen, the admin warning while test
     * mode is on, and the note added here.
     *
     * A shop that wants the old behaviour back returns true from the
     * 'rtbtch_hold_test_payments' filter.
     */
    private static function complete_payment($order, $wc_status, $payment_token)
    {
        if ($order->get_meta('_rtbtch_is_test_order')) {
            if (apply_filters('rtbtch_hold_test_payments', false, $order)) {
                $order->update_status(
                    'on-hold',
                    __('This was a test payment. No real money was received. The order was put on hold instead of being marked paid. Do not ship it.', 'rt-bank-transfer-checkout')
                );
                $order->update_meta_data('_rtbtch_sandbox_success_held', 'yes');
                return;
            }
            if (!$order->get_meta('_rtbtch_test_payment_noted')) {
                $order->update_meta_data('_rtbtch_test_payment_noted', 'yes');
                $order->add_order_note(
                    '<strong>Bank Transfer Gateway</strong><br><br>' .
                    esc_html__('This was a TEST payment made with sandbox keys. No real money was received. Do not ship this order.', 'rt-bank-transfer-checkout')
                );
            }
        }

        // payment_complete() records the transaction id and paid date,
        // reduces stock and moves the order to processing/completed the
        // WooCommerce way. Then honour the configured success status.
        $order->payment_complete($payment_token);
        if ($order->get_status() !== $wc_status) {
            $order->update_status($wc_status, '');
        }
    }

    /**
     * BK-01: the bank sent a settled debit back. Record the code, move the
     * order to "Payment returned" and tell the shop owner.
     */
    private static function apply_return($order, $payload)
    {
        $return_code = sanitize_text_field((string) ($payload['return_code'] ?? ''));
        $reason      = sanitize_text_field((string) ($payload['failure_reason'] ?? ''));
        $token       = sanitize_text_field((string) ($payload['payment_token'] ?? ''));

        /* translators: %s: bank return code such as R01 */
        $detail = $return_code !== '' ? sprintf(__(' (bank reference %s)', 'rt-bank-transfer-checkout'), $return_code) : '';
        $note   = sprintf(
            /* translators: %1$s: bank reference in parentheses, or empty */
            __('The bank returned this bank transfer payment%1$s. The money is no longer in your RT account. Do not ship this order until you have checked it.', 'rt-bank-transfer-checkout'),
            $detail
        );
        if ($reason !== '') {
            $note .= ' ' . $reason;
        }

        $order->update_meta_data('_rtbtch_payment_returned', 'yes');
        $order->update_meta_data('_rtbtch_return_code', $return_code);
        $order->update_meta_data('_rtbtch_returned_at', current_time('mysql'));
        $order->update_status(RTBTCH_RETURNED_STATUS, '');

        rtbtch_notify_admin(
            sprintf(
                /* translators: %s: order number */
                __('Bank transfer payment returned for order #%s', 'rt-bank-transfer-checkout'),
                $order->get_order_number()
            ),
            $note,
            $order
        );
    }

    /**
     * Whether a return for this payment id is already on the order.
     */
    private static function return_already_recorded($order, $token)
    {
        if ($order->get_meta('_rtbtch_payment_returned') !== 'yes') {
            return false;
        }
        $recorded = (string) $order->get_meta('_rtbtch_returned_pay_id');
        return $recorded === '' || $token === '' || hash_equals($recorded, (string) $token);
    }

    /**
     * RT reported a bank return for an order this shop never saw as paid.
     *
     * The return is written on the order with a clear note and the shop owner
     * is told. An order WooCommerce counts as paid (for example one moved to
     * Processing by hand) goes to "Payment returned"; an order still waiting
     * for the money is marked Failed, because the money is not coming. An
     * order already cancelled or refunded keeps its status.
     */
    private static function record_return_without_payment($order, $payload, $event_type)
    {
        $return_code = sanitize_text_field((string) ($payload['return_code'] ?? ''));
        $reason      = sanitize_text_field((string) ($payload['failure_reason'] ?? ''));
        $token       = sanitize_text_field((string) ($payload['payment_token'] ?? ''));

        $was_paid = $order->is_paid() || $order->has_status(['processing', 'completed']);

        $note = $was_paid
            ? __('The bank returned this bank transfer payment. The money is no longer in your RT account. Do not ship this order until you have checked it. To take payment again, ask the customer to pay with a new link or another method.', 'rt-bank-transfer-checkout')
            : __('The bank returned this bank transfer payment before this shop had marked the order as paid. No money was received for this order. Do not ship it. The customer can pay again from their order page.', 'rt-bank-transfer-checkout');

        $details = [];
        if ($reason !== '') {
            /* translators: %s: reason given by the bank */
            $details[] = sprintf(__('Reason from the bank: %s.', 'rt-bank-transfer-checkout'), rtrim($reason, '.'));
        }
        if ($return_code !== '') {
            /* translators: %s: bank return code such as R01 */
            $details[] = sprintf(__('Bank reference: %s.', 'rt-bank-transfer-checkout'), $return_code);
        }
        if (!empty($details)) {
            $note .= ' ' . implode(' ', $details);
        }

        $order->update_meta_data('_rtbtch_payment_returned', 'yes');
        $order->update_meta_data('_rtbtch_return_code', $return_code);
        $order->update_meta_data('_rtbtch_returned_pay_id', $token);
        $order->update_meta_data('_rtbtch_returned_at', current_time('mysql'));
        $order->update_meta_data('_rtbtch_last_event', $event_type);
        $order->update_meta_data('_rtbtch_last_event_time', current_time('mysql'));

        if ($was_paid) {
            $order->update_meta_data('_rtbtch_state', 'returned');
            $order->update_status(RTBTCH_RETURNED_STATUS, $note);
        } elseif ($order->has_status(['cancelled', 'refunded', 'failed'])) {
            $order->update_meta_data('_rtbtch_state', $order->has_status('cancelled') ? 'cancelled' : 'failed');
            $order->add_order_note($note);
            $order->save();
        } else {
            $order->update_meta_data('_rtbtch_state', 'failed');
            $order->update_status('failed', $note);
        }

        rtbtch_notify_admin(
            sprintf(
                /* translators: %s: order number */
                __('Bank transfer payment returned for order #%s', 'rt-bank-transfer-checkout'),
                $order->get_order_number()
            ),
            $note,
            $order
        );
    }

    /**
     * One order note the first time an older payment link reports that it
     * closed while a newer link is in use.
     */
    private static function note_superseded_link($order, $token, $state)
    {
        $noted = $order->get_meta('_rtbtch_superseded_links');
        $noted = is_array($noted) ? array_values(array_filter($noted, 'is_string')) : [];
        if (in_array($token, $noted, true)) {
            return;
        }
        $noted[] = $token;
        $order->update_meta_data('_rtbtch_superseded_links', $noted);
        $order->add_order_note(
            __('An older payment link for this order has closed. The order was not changed, because the customer has a newer payment link.', 'rt-bank-transfer-checkout')
        );
        $order->save();

        RTBTCH_Logger::info('Ignored a status for a superseded payment link.', [
            'order_id' => $order->get_id(),
            'state'    => $state,
        ]);
    }

    /**
     * BK-04: a settled payment arrived for an order that is already paid under
     * another payment id. Never a second payment_complete(); flag it.
     */
    private static function flag_duplicate_payment($order, $token, $event_type)
    {
        $flagged = $order->get_meta('_rtbtch_duplicate_payments');
        $flagged = is_array($flagged) ? array_values(array_filter($flagged, 'is_string')) : [];
        if (in_array($token, $flagged, true)) {
            return;
        }
        $flagged[] = $token;
        $order->update_meta_data('_rtbtch_duplicate_payments', $flagged);
        $order->save();

        RTBTCH_Logger::warning('Duplicate settled payment flagged for an already paid order.', [
            'order_id'   => $order->get_id(),
            'event_type' => $event_type,
        ]);

        rtbtch_notify_admin(
            sprintf(
                /* translators: %s: order number */
                __('Duplicate bank transfer payment on order #%s', 'rt-bank-transfer-checkout'),
                $order->get_order_number()
            ),
            sprintf(
                /* translators: 1: payment id of the duplicate, 2: payment id the order was paid with */
                __('The customer has paid for this order twice (RT payment references %1$s and %2$s). The order was not changed. Refund the extra payment in your RT account.', 'rt-bank-transfer-checkout'),
                $token,
                (string) $order->get_meta('_rtbtch_pay_id')
            ),
            $order
        );
    }

    private static function get_timeline($order)
    {
        $data = $order->get_meta('_rtbtch_timeline', true);

        if (empty($data)) {
            return [];
        }

        // If corrupted string
        if (!is_array($data)) {
            return [];
        }

        // sanitize each entry
        return array_values(array_filter($data, function ($item) {
            return is_array($item) && isset($item['type']);
        }));
    }

    /* =========================================================
     * TIMELINE → ORDER NOTES SYNC
     * ========================================================= */
    private static function sync_order_notes($order)
    {
        $timeline = self::get_timeline($order);

        if (empty($timeline)) {
            return;
        }

        $failed_events = [];
        $success_event = null;
        $cancel_event  = null;
        $seen_failed   = [];

        /**
         * SINGLE PASS TIMELINE PARSE
         */
        foreach ($timeline as $event) {

            $type  = $event['type'] ?? '';
            $token = trim((string) ($event['payment_token'] ?? ''));

            /**
             * FAILED EVENTS
             */
            if ($type === 'failed') {

                if (
                    !empty($token) &&
                    !isset($seen_failed[$token])
                ) {
                    $seen_failed[$token] = true;

                    $failed_events[] = $event;
                }
            }

            /**
             * SUCCESS EVENT
             */
            if (
                $type === 'success' &&
                !$success_event
            ) {
                $success_event = $event;
            }

            /**
             * CANCEL EVENT
             */
            if (
                $type === 'cancelled' &&
                !$cancel_event
            ) {
                $cancel_event = $event;
            }
        }

        /**
         * FAILED NOTES
         */
        $already_synced = (int) $order->get_meta('_rtbtch_failed_note_count');

        $actual_failed_count = count($failed_events);

        if ($actual_failed_count > $already_synced) {

            for ($i = $already_synced; $i < $actual_failed_count; $i++) {

                $event = $failed_events[$i];

                $attempt_number = $i + 1;

                $order->add_order_note(
                    self::build_order_note(
                        /* translators: %d: attempt number */
                        sprintf(__('Payment attempt %d did not go through. No money was received.', 'rt-bank-transfer-checkout'), $attempt_number),
                        $event['payment_token'] ?? '',
                        $event['event_type'] ?? ''
                    )
                );
            }

            $order->update_meta_data(
                '_rtbtch_failed_note_count',
                $actual_failed_count
            );
        }

        /**
         * SUCCESS NOTE
         */
        if (
            $success_event &&
            !$order->get_meta('_rtbtch_success_note_added')
        ) {

            $order->add_order_note(
                self::build_order_note(
                    __('Payment received. The money has arrived in your RT account.', 'rt-bank-transfer-checkout'),
                    $success_event['payment_token'] ?? '',
                    $success_event['event_type'] ?? ''
                )
            );

            $order->update_meta_data(
                '_rtbtch_success_note_added',
                'yes'
            );
        }

        /**
         * CANCEL NOTE
         */
        if (
            $cancel_event &&
            !$order->get_meta('_rtbtch_cancel_note_added')
        ) {

            $order->add_order_note(
                self::build_order_note(
                    __('The customer cancelled the payment. No money was received.', 'rt-bank-transfer-checkout'),
                    $cancel_event['payment_token'] ?? '',
                    $cancel_event['event_type'] ?? ''
                )
            );

            $order->update_meta_data(
                '_rtbtch_cancel_note_added',
                'yes'
            );
        }

        $order->save();
    }

    private static function build_order_note(
        $title,
        $payment_token,
        $event_type
    ) {

        $source = match ($event_type) {
            'popup_close'    => 'Customer Return from Payment Page',
            'redirect'       => 'Customer Redirect',
            'redirect_check' => 'Customer Status Check',
            'webhook_update' => 'Webhook',
            'api_sync'       => 'Automatic Status Check',
            default          => 'System'
        };

        // Decode Base64 payment token if possible
        $decoded_payment_id = base64_decode($payment_token, true);

        if (empty($decoded_payment_id)) {
            $decoded_payment_id = $payment_token;
        }

        return sprintf(
            '<strong>Bank Transfer Gateway</strong><br><br>
            <strong>%s</strong><br><br>
            <strong>Payment ID:</strong> %s<br>
            <strong>Updated Via:</strong> %s<br>
            <strong>Recorded At:</strong> %s',
            esc_html($title),
            esc_html($decoded_payment_id),
            esc_html($source),
            esc_html(current_time('F j, Y \a\t g:i A'))
        );
    }

    /* =========================================================
     * STATE RESOLUTION
     * ========================================================= */

    /**
     * Map a status word from RT to an engine state.
     *
     * RT's contract (payment backend, wordpress/order_sync.py): "success" is
     * sent only once the ACH debit has COMPLETED, i.e. the funds settled
     * (BK-02). "processing" means the customer authorised the debit and it is
     * in flight; "pending" means the link is open and nothing has happened.
     * "returned" (with return_code) is a settled debit the bank sent back.
     */
    public static function map_status($status)
    {
        $status = is_string($status) && $status !== '' ? strtolower(trim($status)) : null;

        return match ($status) {
            'success', 'paid', 'completed', 'settled', 'succeeded'            => 'success',
            'failed', 'rejected', 'declined'                                   => 'failed',
            'cancelled', 'canceled'                                            => 'cancelled',
            'expired'                                                          => 'expired',
            'processing', 'submitted', 'submitting', 'authorized', 'authorised', 'in_flight', 'in-flight' => 'processing',
            'pending', 'initiated', 'created', 'open', 'awaiting'              => 'pending',
            'returned', 'reversed', 'reversal', 'nsf', 'chargeback', 'charged_back', 'disputed', 'dispute', 'refunded', 'refund' => 'returned',
            default                                                            => null
        };
    }

    private static function resolve_state($payload)
    {
        $status = $payload['status']
            ?? $payload['payment_status']
            ?? $payload['transaction_status']
            ?? $payload['order_status']
            ?? null;

        return self::map_status($status);
    }

    /* =========================================================
     * NORMALIZATION
     * ========================================================= */
    private static function normalize_state($state)
    {
        return match ($state) {
            'completed' => 'success',
            'canceled'  => 'cancelled',
            RTBTCH_RETURNED_STATUS => 'returned',
            default     => $state
        };
    }

    /* =========================================================
     * TRANSITIONS
     * ========================================================= */
    private static function can_transition($from, $to)
    {
        if ($from === 'success') return false;
        if ($from === $to) return true;

        // 'expired' and 'cancelled' are reported by the RT backend webhook once
        // a link dies unpaid or the payer abandons an open attempt. A bank
        // transfer can still settle after the attempt was closed on the portal,
        // so 'success' stays reachable from every non-final state (handle_event
        // enforces the same rule). 'processing' (debit in flight) is reachable
        // from every open or closed-but-retried state; 'returned' only follows
        // 'success' (handle_event).
        $map = [
            'pending'        => ['pending', 'cancelled', 'processing', 'success', 'failed', 'expired', 'on-hold'],
            'on-hold'        => ['pending', 'cancelled', 'processing', 'success', 'failed', 'expired', 'on-hold'],
            'checkout-draft' => ['pending', 'cancelled', 'processing', 'success', 'failed', 'expired', 'on-hold'],
            'failed'         => ['failed', 'success', 'processing', 'cancelled', 'expired', 'pending'],
            'processing'     => ['processing', 'success', 'failed', 'cancelled', 'expired'],
            'cancelled'      => ['cancelled', 'success', 'processing', 'pending'],
            'expired'        => ['expired', 'success', 'processing', 'pending'],
            'returned'       => ['returned'],
        ];

        return in_array($to, $map[$from] ?? [], true);
    }

    /* =========================================================
     * CURRENT STATE
     * ========================================================= */
    private static function get_state($order)
    {
        $wc_status = $order->get_status();

        // An order cancelled in WooCommerce (admin or customer) is cancelled for the
        // engine too, whatever the last recorded engine state was.
        if ($wc_status === 'cancelled') {
            return 'cancelled';
        }

        if ($wc_status === RTBTCH_RETURNED_STATUS) {
            return 'returned';
        }

        $meta_state = $order->get_meta('_rtbtch_state');
        if (!empty($meta_state)) {
            return $meta_state;
        }

        // No engine state recorded yet: fall back to the WooCommerce status so an
        // 'on-hold' or 'checkout-draft' order is still a valid starting point.
        return !empty($wc_status) ? $wc_status : 'pending';
    }

    /**
     * Whether the order's ACH debit is in flight (authorised, not settled).
     */
    public static function is_in_flight($order)
    {
        return $order instanceof WC_Order && self::normalize_state(self::get_state($order)) === 'processing';
    }

    /* =========================================================
     * SUCCESS STATUS
     * ========================================================= */
    private static function get_success_wc_status()
    {
        $settings = rtbtch_get_settings();
        $status = $settings['order_status'] ?? 'processing';

        return in_array($status, ['processing','completed'], true)
            ? $status
            : 'processing';
    }

    /* =========================================================
     * EVENT ID (webhook dedupe only)
     * ========================================================= */
    private static function generate_event_id($type, $payload)
    {
        return hash('sha256', implode('|', [
            $type,
            $payload['status'] ?? '',
            $payload['payment_token'] ?? ''
        ]));
    }

    private static function is_duplicate_event($order_id, $event_id)
    {
        return get_transient("rtbtch_event_{$order_id}_{$event_id}") !== false;
    }

    private static function mark_event($order_id, $event_id)
    {
        set_transient("rtbtch_event_{$order_id}_{$event_id}", 1, self::EVENT_TTL);
    }

    /* =========================================================
     * RESPONSE
     * ========================================================= */
    private static function safe_response($order, $reason, $state = null)
    {
        return [
            'ok' => true,
            'reason' => $reason,
            'order_id' => $order->get_id(),
            'state' => $state ?? self::get_state($order)
        ];
    }

    public static function resolve_final_state($order, $api_status = null)
    {
        // 1. PRIMARY: engine state (validated)
        $state = self::normalize_state(self::get_state($order));

        if (!empty($state) && in_array($state, ['pending','processing','success','failed','cancelled','expired','returned'], true)) {
            return $state;
        }

        // 2. SAFETY: API status (current response)
        if (!empty($api_status) && is_string($api_status)) {
            $mapped = self::map_status($api_status);

            if ($mapped) {
                return $mapped;
            }
        }

        // 3. BACKUP: WooCommerce status
        if ($order->has_status(['processing', 'completed'])) {
            return 'success';
        }

        if ($order->has_status(['failed'])) {
            return 'failed';
        }

        if ($order->has_status(['cancelled'])) {
            return 'cancelled';
        }

        return null;
    }
}
