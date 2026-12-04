<?php

/**
 * Idempotency records for translation-group creation requests.
 *
 * @package ExtensionsForPolylang
 */

namespace Ryadel\ExtensionsForPolylang\Rest\Tools;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

/**
 * Coordinates retries for post-creation requests that provide an Idempotency-Key.
 *
 * Keys are scoped to the current site and user. Successful responses are retained for 30 days;
 * unresolved claims are kept so a retry cannot silently create a duplicate translation group.
 */
final class Idempotency {

    // Prefix for the WordPress options that hold idempotency records.
    const OPTION_PREFIX     = 'ryadel_efpl_idempotency_';

    // Transient used to limit how often expired records are scanned.
    const CLEANUP_TRANSIENT = 'ryadel_efpl_idempotency_cleanup';

    // How long to retain a successful response for replay, in seconds.
    const RETENTION_SECONDS = 2592000;

    // How long a request may remain processing before it is treated as abandoned.
    const STALE_SECONDS     = 3600;

    // Minimum time between cleanup scans, in seconds.
    const CLEANUP_INTERVAL  = 3600;

    /**
     * Claims a key or returns the outcome for a request that already used it.
     *
     * @param WP_REST_Request $request Request.
     * @return array|WP_Error|WP_REST_Response|null Claim data for a new request, an error for a rejected retry,
     *                                               a saved response for a completed request, or null when no key was sent.
     */
    public function claim(WP_REST_Request $request) {
        $key = $request->get_header('Idempotency-Key');

        // An absent header opts out; a present but invalid value is rejected below.
        if (null === $key) {
            return null;
        }

        $key = is_string($key) ? trim($key) : '';

        if ('' === $key || strlen($key) > 200 || preg_match('/[\x00-\x1F\x7F]/', $key)) {
            return new WP_Error(
                'efpl_idempotency_key_invalid',
                __('The Idempotency-Key header must be non-empty and at most 200 characters.', 'ryadel-extensions-for-polylang'),
                array('status' => 400)
            );
        }

        $encoded_request = wp_json_encode($request->get_params(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($encoded_request)) {
            return new WP_Error(
                'efpl_idempotency_request_invalid',
                __('The request could not be fingerprinted.', 'ryadel-extensions-for-polylang'),
                array('status' => 400)
            );
        }

        // Fingerprint the payload and scope the key without storing the raw key.
        $request_hash = hash('sha256', $encoded_request);
        $key_hash     = hash('sha256', get_current_blog_id() . ':' . get_current_user_id() . ':' . $key);
        $option_name  = self::OPTION_PREFIX . $key_hash;

        $this->prune_expired_records();

        $record = get_option($option_name, false);
        if (is_array($record) && 'completed' === ($record['state'] ?? null) && (int) ($record['expires_at'] ?? 0) <= time()) {
            delete_option($option_name);
            $record = get_option($option_name, false);
        }

        if (false === $record) {
            $record = array(
                'state'        => 'processing',
                'request_hash' => $request_hash,
                'started_at'   => time(),
            );

            // add_option() only inserts an unused name, so concurrent requests cannot both claim this key.
            if (add_option($option_name, $record, '', false)) {
                return array(
                    'option_name'  => $option_name,
                    'request_hash' => $request_hash,
                );
            }

            // Another request may have inserted the record after the lookup above.
            $record = get_option($option_name, false);
        }

        if (! is_array($record)) {
            return new WP_Error(
                'efpl_idempotency_record_unavailable',
                __('The idempotency record could not be read. Retry the same request later.', 'ryadel-extensions-for-polylang'),
                array('status' => 503)
            );
        }

        if (! is_string($record['request_hash'] ?? null) || ! hash_equals($record['request_hash'], $request_hash)) {
            return new WP_Error(
                'efpl_idempotency_conflict',
                __('This Idempotency-Key was already used with a different request payload.', 'ryadel-extensions-for-polylang'),
                array('status' => 409)
            );
        }

        if ('completed' === ($record['state'] ?? null) && is_array($record['response'] ?? null)) {
            $response = new WP_REST_Response(
                $record['response']['data'] ?? null,
                (int) ($record['response']['status'] ?? 201)
            );
            $response->header('Idempotency-Replayed', 'true');

            return $response;
        }

        if ('processing' === ($record['state'] ?? null)) {
            // A timed-out request may have created only part of the group; block automatic retries for reconciliation.
            if ((int) ($record['started_at'] ?? 0) < time() - self::STALE_SECONDS) {
                $record['state'] = 'stale';
                update_option($option_name, $record, false);

                return new WP_Error(
                    'efpl_idempotency_stale',
                    __('A previous request with this key may have partially created posts. Reconcile those posts before retrying with a new key.', 'ryadel-extensions-for-polylang'),
                    array('status' => 409)
                );
            }

            return new WP_Error(
                'efpl_idempotency_in_progress',
                __('A request with this Idempotency-Key is still processing. Retry the same request later.', 'ryadel-extensions-for-polylang'),
                array('status' => 409)
            );
        }

        return new WP_Error(
            'efpl_idempotency_unresolved',
            __('A previous request with this key did not finish cleanly. Reconcile its posts before retrying with a new key.', 'ryadel-extensions-for-polylang'),
            array('status' => 409)
        );
    }

    /**
     * Saves a successful response so an identical retry can receive it without creating posts again.
     *
     * @param array            $claim    Claimed key and request fingerprint.
     * @param WP_REST_Response $response Successful response.
     * @return true|WP_Error True when the completed record is verified, or an error if the claim was lost or the save failed.
     */
    public function complete(array $claim, WP_REST_Response $response) {
        $record = get_option($claim['option_name'], false);

        // Do not complete a record that no longer belongs to this request.
        if (! is_array($record) || 'processing' !== ($record['state'] ?? null) || $claim['request_hash'] !== ($record['request_hash'] ?? null)) {
            return new WP_Error(
                'efpl_idempotency_claim_lost',
                __('The request completed but its idempotency claim could not be verified.', 'ryadel-extensions-for-polylang'),
                array('status' => 500)
            );
        }

        $record['state']      = 'completed';
        $record['expires_at'] = time() + self::RETENTION_SECONDS;
        $record['response']   = array(
            'data'   => $response->get_data(),
            'status' => $response->get_status(),
        );

        update_option($claim['option_name'], $record, false);
        // Verify the stored state before reporting success; the posts already exist if this check fails.
        $saved = get_option($claim['option_name'], false);
        if (! is_array($saved) || 'completed' !== ($saved['state'] ?? null) || $claim['request_hash'] !== ($saved['request_hash'] ?? null)) {
            return new WP_Error(
                'efpl_idempotency_save_failed',
                __('The posts were created, but the idempotent response could not be stored.', 'ryadel-extensions-for-polylang'),
                array('status' => 500)
            );
        }

        return true;
    }

    /**
     * Releases a key after a handled error and successful route rollback.
     *
     * The ownership and state checks prevent this request from deleting a claim that has since changed.
     *
     * @param array $claim Claimed key and request fingerprint.
     * @return void
     */
    public function release(array $claim) {
        $record = get_option($claim['option_name'], false);
        if (is_array($record) && 'processing' === ($record['state'] ?? null) && $claim['request_hash'] === ($record['request_hash'] ?? null)) {
            delete_option($claim['option_name']);
        }
    }

    /**
     * Marks a claim unresolved so retries cannot duplicate possibly partial content.
     *
     * Failed claims intentionally have no automatic expiry; an operator must reconcile the content before reuse.
     *
     * @param array $claim Claimed key and request fingerprint.
     * @return void
     */
    public function fail(array $claim) {
        $record = get_option($claim['option_name'], false);
        if (is_array($record) && 'processing' === ($record['state'] ?? null) && $claim['request_hash'] === ($record['request_hash'] ?? null)) {
            $record['state']     = 'failed';
            $record['failed_at'] = time();
            update_option($claim['option_name'], $record, false);
        }
    }

    /**
     * Removes expired successful-response records in bounded, rate-limited batches.
     *
     * Processing, stale, and failed records are not cleaned up: they may represent content that needs reconciliation.
     *
     * @return void
     */
    private function prune_expired_records() {
        // Cleanup is opportunistic and runs at most once per interval across requests.
        if (false !== get_transient(self::CLEANUP_TRANSIENT)) {
            return;
        }

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Cleanup only this plugin's expired idempotency options.
        // Limit each scan so an expired-record backlog cannot make one request perform unbounded cleanup.
        $option_names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value LIKE %s ORDER BY option_id ASC LIMIT 100",
                $wpdb->esc_like(self::OPTION_PREFIX) . '%',
                '%expires_at%'
            )
        );

        if (is_array($option_names)) {
            foreach ($option_names as $option_name) {
                $record = get_option($option_name, false);
                if (is_array($record) && 'completed' === ($record['state'] ?? null) && (int) ($record['expires_at'] ?? 0) <= time()) {
                    delete_option($option_name);
                }
            }
        }

        set_transient(self::CLEANUP_TRANSIENT, 1, self::CLEANUP_INTERVAL);
    }
}
