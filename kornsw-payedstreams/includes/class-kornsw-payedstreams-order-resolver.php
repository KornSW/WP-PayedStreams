<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Resolves a Digistore24 order id (thank-you page / media library filter) and decides
 * whether the order belongs to a WordPress user. The assignment uses the same rule as
 * the rest of the plugin: wpCustomerIdentity in "custom" first, buyer email otherwise.
 * Results are cached per user and order, so reloading the page does not call the API again.
 */
class KornSW_PayedStreams_Order_Resolver
{
    const StateOwned = 'owned';
    const StateForeign = 'foreign';
    const StateUnavailable = 'unavailable';

    private $Repository;

    public function __construct($Repository)
    {
        $this->Repository = $Repository;
    }

    /**
     * Returns the order id if it looks like a Digistore24 order id, otherwise ''.
     */
    public static function SanitizeOrderId($Value)
    {
        if (!is_scalar($Value)) { return ''; }
        $Value = trim((string)$Value);
        if ($Value === '' || strlen($Value) > 64 || !preg_match('/^[A-Za-z0-9_\-]+$/', $Value)) { return ''; }
        return $Value;
    }

    /**
     * Reads and sanitizes an order id from the current request ('' if missing or invalid).
     */
    public static function GetOrderIdFromRequest($ParameterName)
    {
        if (!isset($_GET[$ParameterName])) { return ''; }
        return self::SanitizeOrderId(wp_unslash($_GET[$ParameterName]));
    }

    /**
     * Returns array('state'=>owned|foreign|unavailable, 'product_ids'=>array()).
     * Product ids are only returned for owned orders, so nothing about foreign orders is exposed.
     */
    public function Resolve($OrderId, $UserId)
    {
        $Foreign = array('state'=>self::StateForeign, 'product_ids'=>array());
        $OrderId = self::SanitizeOrderId($OrderId);
        $UserId = intval($UserId);
        if ($OrderId === '' || $UserId <= 0) { return $Foreign; }
        $User = get_userdata($UserId);
        if (!$User) { return $Foreign; }

        $CacheKey = 'kornsw_ps_order_' . md5($UserId . '|' . $OrderId);
        $Cached = get_transient($CacheKey);
        if (is_array($Cached) && isset($Cached['state']) && isset($Cached['product_ids'])) { return $Cached; }

        $Purchase = null;
        try {
            $Purchase = (new KornSW_PayedStreams_Digistore_Client())->GetPurchase($OrderId);
        } catch (KornSW_PayedStreams_Digistore_Api_Error $Ex) {
            // Digistore24 rejected the order id (unknown, typo or not one of our products).
            KornSW_PayedStreams_Logger::Log('WARNING', 'Digistore24', 'Bestellung von der Dankeseite nicht abrufbar: ' . $Ex->getMessage(), array('order_id'=>$OrderId,'user_id'=>$UserId));
            $Purchase = null;
        } catch (Exception $Ex) {
            KornSW_PayedStreams_Logger::Exception('Digistore24', $Ex, array('context'=>'order_resolve','order_id'=>$OrderId,'user_id'=>$UserId));
            // Not cached: the next page load retries.
            return array('state'=>self::StateUnavailable, 'product_ids'=>array());
        }

        $IsOwned = $this->IsOwnedBy($Purchase, $UserId);

        if (!$IsOwned) {
            KornSW_PayedStreams_Logger::Log('INFO', 'Digistore24', 'Bestellung von der Dankeseite konnte dem Benutzer nicht zugeordnet werden.', array(
                'order_id'=>$OrderId,
                'user_id'=>$UserId,
                'buyer_email_hash'=>is_array($Purchase) && $Purchase['buyer_email'] !== '' ? hash('sha256', strtolower(trim($Purchase['buyer_email']))) : '',
            ));
            // Short cache only: the user may log in with another account or support may fix the data.
            set_transient($CacheKey, $Foreign, 5 * MINUTE_IN_SECONDS);
            return $Foreign;
        }

        $this->GrantFromPurchase($UserId, $Purchase);
        $Result = array('state'=>self::StateOwned, 'product_ids'=>$Purchase['product_ids']);
        set_transient($CacheKey, $Result, DAY_IN_SECONDS);
        return $Result;
    }

    /**
     * Shared assignment rule (wpCustomerIdentity in "custom" first, buyer email otherwise):
     * the order belongs to the user if the rule resolves to exactly this user.
     */
    private function IsOwnedBy($Purchase, $UserId)
    {
        if (!is_array($Purchase) || empty($Purchase['product_ids'])) { return false; }
        $Custom = isset($Purchase['custom']) ? (string)$Purchase['custom'] : '';
        $OwnerUserId = KornSW_PayedStreams_Customer_Identity::ResolveBuyerUserId($Custom, (string)$Purchase['buyer_email']);
        return $OwnerUserId > 0 && $OwnerUserId === intval($UserId);
    }

    /**
     * Unlocks the products of an owned order directly from the getPurchase data, so purchases
     * made with a different email (assigned via wpCustomerIdentity) work without a prior IPN.
     * Only ever writes VALID entitlements and only for products that are not unlocked yet, so a
     * differently structured API response can never revoke an existing unlock.
     */
    private function GrantFromPurchase($UserId, $Purchase)
    {
        if (!is_array($Purchase) || !isset($Purchase['raw']) || !is_array($Purchase['raw'])) { return; }
        $Validity = (new KornSW_PayedStreams_Digistore_Client())->DetermineValidity($Purchase['raw']);
        if (!$Validity['valid']) { return; }
        $Valid = array_flip($this->Repository->GetValidProductIdsForUser($UserId));
        foreach ($Purchase['product_ids'] as $ProductId) {
            if (isset($Valid[(string)$ProductId])) { continue; }
            $this->Repository->UpsertEntitlement($UserId, (string)$ProductId, true, $Validity['status'], $Validity['valid_until'], $Purchase['raw']);
        }
    }

    /**
     * If none of the ordered products is unlocked yet (IPN delayed or lost), the order is
     * re-checked and the purchases of the user are synchronized immediately instead of waiting
     * for the regular 6h refresh. Throttled to once per minute, so reloading the thank-you page
     * cannot flood the API.
     */
    public function EnsureEntitlements($UserId, $Email, $ProductIds, $OrderId = '')
    {
        $Valid = array_flip($this->Repository->GetValidProductIdsForUser($UserId));
        foreach ($ProductIds as $ProductId) {
            if (isset($Valid[(string)$ProductId])) { return; }
        }
        $LastSync = intval(get_user_meta($UserId, 'kornsw_ps_last_purchase_sync', true));
        if ($LastSync && time() - $LastSync < MINUTE_IN_SECONDS) { return; }
        try {
            $Client = new KornSW_PayedStreams_Digistore_Client();
            if (self::SanitizeOrderId($OrderId) !== '') {
                $Purchase = $Client->GetPurchase($OrderId);
                if ($this->IsOwnedBy($Purchase, $UserId)) { $this->GrantFromPurchase($UserId, $Purchase); }
            }
            $Client->SyncUserPurchases($UserId, $Email, $this->Repository);
            update_user_meta($UserId, 'kornsw_ps_last_purchase_sync', time());
        } catch (Exception $Ex) {
            KornSW_PayedStreams_Logger::Exception('Digistore24', $Ex, array('context'=>'order_resolve_sync','user_id'=>$UserId));
        }
    }
}
