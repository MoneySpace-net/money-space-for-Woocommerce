<?php

namespace MoneySpace;

class Mslogs
{
    /** WP-Cron hook that deletes expired log rows. */
    const CLEANUP_HOOK = 'moneyspace_ms_logs_cleanup';

    /** Option that records the last log-data migration that ran. */
    const DATA_VERSION_OPTION = 'moneyspace_ms_logs_data_version';

    /** Bump to re-run the migration in maybe_upgrade(). */
    const DATA_VERSION = '2';

    /** Default number of days log rows are kept. */
    const RETENTION_DAYS = 30;

    public $table_name;

    public function __construct()
    {

        global $wpdb;
        
        $this->table_name = $wpdb->prefix . 'ms_logs';

        // Avoid repeated schema checks on every request.
        if ('1' !== get_option('moneyspace_ms_logs_table_ready')) {
            // Use prepare; direct schema queries are acceptable here.
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $table_check = $wpdb->get_var(
                $wpdb->prepare('SHOW TABLES LIKE %s', $this->table_name)
            );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

            if ($table_check !== $this->table_name) {
                $charset_collate = $wpdb->get_charset_collate();
                $sql = "CREATE TABLE {$this->table_name} (
                     id mediumint(9) NOT NULL AUTO_INCREMENT,
                     response text NOT NULL,
                     m_func_type text NOT NULL,
                     m_func_desc text NOT NULL,
                     m_datetime text NOT NULL,
                     m_other text NOT NULL,
                     UNIQUE KEY id (id)
                ) $charset_collate;";
                require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
                dbDelta($sql);

                // Mark table as ready after creation attempt.
                update_option('moneyspace_ms_logs_table_ready', '1', true);
            } else {
                update_option('moneyspace_ms_logs_table_ready', '1', true);
            }
        }
    }

    /**
     * Run once per data version: delete rows written by earlier versions,
     * which could hold customer details. Also make sure cleanup is scheduled.
     *
     * @return void
     */
    public static function maybe_upgrade()
    {
        if (self::DATA_VERSION !== get_option(self::DATA_VERSION_OPTION)) {
            self::delete_rows();
            update_option(self::DATA_VERSION_OPTION, self::DATA_VERSION, true);
        }

        if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK);
        }
    }

    /**
     * WP-Cron callback: delete rows older than the retention period.
     * The period can be changed with the moneyspace_ms_logs_retention_days filter.
     *
     * @return void
     */
    public static function delete_expired_rows()
    {
        $days = max(1, (int) apply_filters('moneyspace_ms_logs_retention_days', self::RETENTION_DAYS));
        self::delete_rows(gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS));
    }

    /**
     * Delete log rows, either all of them or those older than $before.
     *
     * @param string $before Optional 'Y-m-d H:i:s' (UTC) cut-off.
     * @return void
     */
    private static function delete_rows($before = '')
    {
        global $wpdb;

        $table = $wpdb->prefix . 'ms_logs';
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            return;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($table !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table))) {
            return;
        }

        if ('' === $before) {
            $wpdb->query("DELETE FROM `$table`");
        } else {
            $wpdb->query($wpdb->prepare("DELETE FROM `$table` WHERE m_datetime < %s", $before));
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        wp_cache_delete('ms_logs_recent_200', 'moneyspace_ms_logs');
    }

    public function insert($response, $m_type, $m_status, $m_datetime, $m_other)
    {
        global $wpdb;
        $table = $this->table_name;

        // Truncate large payloads to avoid oversized rows and timeouts
        $truncate = function($val) {
            if (!is_string($val)) {
                $val = wp_json_encode($val);
            }
            if ($val === null) {
                $val = '';
            }
            $max = 65535; // TEXT limit safeguard
            return mb_strimwidth($val, 0, $max, '');
        };

        $data = array(
            'response' => $truncate($response),
            'm_func_type' => $truncate($m_type),
            'm_func_desc' => $truncate($m_status),
            'm_datetime' => $truncate($m_datetime),
            'm_other' => $truncate($m_other)
        );
        $format = array('%s', '%s', '%s', '%s', '%s');
        $wpdb->insert($table, $data, $format); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

        // Invalidate caches for log reads.
        wp_cache_delete('ms_logs_recent_200', 'moneyspace_ms_logs');
        wp_cache_delete('ms_logs_type_' . md5((string) $m_type), 'moneyspace_ms_logs');

        return $wpdb->insert_id;
    }

    public function get()
    {
        global $wpdb;

        $cache_key = 'ms_logs_recent_200';
        $cached = wp_cache_get($cache_key, 'moneyspace_ms_logs');
        if (false !== $cached) {
            return $cached;
        }

        $table = $this->table_name;

        // Validate table name
        if (
            strpos($table, $wpdb->prefix) !== 0 ||
            !preg_match('/^[a-zA-Z0-9_]+$/', $table)
        ) {
            return array();
        }
        $table_safe = esc_sql($table);
        $limit = 200;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $results = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT * FROM `$table_safe` ORDER BY id DESC LIMIT %d",
                $limit
            )
        ); 
        

        wp_cache_set($cache_key, $results, 'moneyspace_ms_logs', 60);

        return $results;
    }

    public function getType($m_func_type)
    {
        global $wpdb;

        $cache_key = 'ms_logs_type_' . md5((string) $m_func_type);
        $cached = wp_cache_get($cache_key, 'moneyspace_ms_logs');
        if (false !== $cached) {
            return $cached;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
        $table = $this->table_name;
        global $wpdb;
        if (strpos($table, $wpdb->prefix) !== 0 || !preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            return array();
        }

        $table_safe = esc_sql($table);
        $limit = 200;
        $results = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT * FROM `$table_safe` WHERE m_func_type = %s ORDER BY id DESC LIMIT %d",
                [$m_func_type, $limit]
            )
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery

        wp_cache_set($cache_key, $results, 'moneyspace_ms_logs', 60);
        return $results;
    }
}