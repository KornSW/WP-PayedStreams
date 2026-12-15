<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Keeps product prices current without exposing an unthrottled Digistore24 API call:
 * - on demand (purchase dialog): live getProduct only if the cached product is older than
 *   15 minutes - and at most one attempt per product and 15 minutes, also if it fails;
 * - administrators may force a live call ("Preis aktualisieren");
 * - WP-Cron every 4 hours for all visible products.
 * Together with the price, the payment plans of the product are refreshed (listPaymentPlans).
 * The cached product always stays as it is if Digistore24 is not reachable.
 */
class KornSW_PayedStreams_Price_Refresh
{
    const CronHook = 'kornsw_ps_refresh_prices';
    const CronSchedule = 'kornsw_ps_every_4_hours';
    const MaxAgeSeconds = 900; // 15 minutes

    private $Repository;

    public function __construct($Repository)
    {
        $this->Repository = $Repository;
    }

    public function Register()
    {
        add_filter('cron_schedules', array($this, 'AddCronSchedule'));
        add_action(self::CronHook, array($this, 'RefreshAll'));
        add_action('init', array($this, 'EnsureCronScheduled'));
    }

    public function AddCronSchedule($Schedules)
    {
        if (!isset($Schedules[self::CronSchedule])) {
            $Schedules[self::CronSchedule] = array('interval'=>4 * HOUR_IN_SECONDS, 'display'=>'Alle 4 Stunden (PayedStreams Preise)');
        }
        return $Schedules;
    }

    /**
     * Scheduled on boot (activation hooks do not run on plugin updates).
     */
    public function EnsureCronScheduled()
    {
        if (!wp_next_scheduled(self::CronHook)) {
            wp_schedule_event(time() + 10 * MINUTE_IN_SECONDS, self::CronSchedule, self::CronHook);
        }
    }

    public static function Unschedule()
    {
        wp_clear_scheduled_hook(self::CronHook);
    }

    /**
     * Returns the (possibly refreshed) cached product row, null if the product is unknown.
     */
    public function RefreshIfStale($ProductId, $Force = false)
    {
        $Cached = $this->Repository->GetProduct($ProductId);
        if (!$Cached) { return null; }
        if (!$Force) {
            if ($this->GetAgeSeconds($Cached) <= self::MaxAgeSeconds) { return $Cached; }
            // One attempt per product and 15 minutes, also if Digistore24 fails.
            $LockKey = 'kornsw_ps_price_lock_' . md5((string)$ProductId);
            if (get_transient($LockKey)) { return $Cached; }
            set_transient($LockKey, 1, self::MaxAgeSeconds);
        }
        try {
            $Live = (new KornSW_PayedStreams_Digistore_Client())->GetProduct($ProductId);
            if ($Live) {
                $this->Repository->UpsertProduct($Live);
                $Cached = $this->Repository->GetProduct($ProductId);
            }
        } catch (Exception $Ex) {
            KornSW_PayedStreams_Logger::Exception('Digistore24', $Ex, array('product_id'=>(string)$ProductId,'fallback'=>'cache'));
        }
        $this->RefreshPaymentPlans($ProductId);
        return $Cached;
    }

    /**
     * Loads the payment plans of a product live; on any error the cached plans stay as they are.
     */
    public function RefreshPaymentPlans($ProductId)
    {
        try {
            $Plans = (new KornSW_PayedStreams_Digistore_Client())->ListPaymentPlans($ProductId);
            // Never replace known plans by a worse answer (empty list or plans without amounts):
            // a Digistore24 product always has at least one plan, so that is a format/API issue.
            $Cached = $this->Repository->GetPaymentPlans($ProductId);
            if (!empty($Cached) && (!$this->HasAmounts($Plans) && $this->HasAmounts($Cached) || empty($Plans))) { return false; }
            $this->Repository->SavePaymentPlans($ProductId, $Plans);
            return true;
        } catch (Exception $Ex) {
            KornSW_PayedStreams_Logger::Exception('Digistore24', $Ex, array('product_id'=>(string)$ProductId,'context'=>'payment_plans','fallback'=>'cache'));
            return false;
        }
    }

    private function HasAmounts($Plans)
    {
        foreach ((array)$Plans as $Plan) {
            if (is_array($Plan) && (isset($Plan['first_amount']) || isset($Plan['other_amounts']))) { return true; }
        }
        return false;
    }

    /**
     * Cron: refreshes all visible products that are older than 15 minutes.
     */
    public function RefreshAll()
    {
        if (trim((string)get_option('kornsw_ps_digistore_api_key', '')) === '') { return; }
        $Count = 0;
        foreach ($this->Repository->GetProducts(true) as $Product) {
            if ($this->GetAgeSeconds($Product) <= self::MaxAgeSeconds) { continue; }
            $this->RefreshIfStale((string)$Product['external_id'], true);
            $Count++;
        }
        KornSW_PayedStreams_Logger::Log('INFO', 'Digistore24', 'Preise zyklisch aktualisiert.', array('count'=>$Count));
    }

    private function GetAgeSeconds($Product)
    {
        if (empty($Product['synced_at'])) { return PHP_INT_MAX; }
        $Timestamp = strtotime($Product['synced_at'] . ' UTC');
        if ($Timestamp === false) { return PHP_INT_MAX; }
        return time() - $Timestamp;
    }
}
