<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Installation-independent customer identity of a WordPress user, used to assign Digistore24
 * purchases (sent as "custom" to the order form and returned in IPN / getPurchase).
 *
 * Normative definition: skill .agents/skills/wp-customer-identity/SKILL.md (leading copy in
 * WP-CustomerCenter). Keep this class identical in behaviour to WP-CustomerCenter
 * src/CustomerIdentity.php.
 *
 * - User meta "wpCustomerIdentity" (deliberately global, no plugin prefix): a comma-separated
 *   list of identities, each a UUID v4 in lower case without '-' (exactly 32 hex characters).
 *   The first entry is the primary identity. Created on demand, never overwritten or removed.
 *   When two installations/accounts are merged, the lists are joined ("a,b").
 * - Digistore24 "custom" of a logged-in checkout is exactly the bare primary identity.
 * - Used ONLY to assign purchases, never to log anybody in.
 */
class KornSW_PayedStreams_Customer_Identity
{
    const MetaKey = 'wpCustomerIdentity';

    /**
     * True for a well-formed identity (exactly 32 lower case hex characters).
     */
    public static function IsWellFormed($Identity)
    {
        return is_string($Identity) && preg_match('/^[0-9a-f]{32}$/', $Identity) === 1;
    }

    /**
     * Identities of a stored meta value, in order, trimmed, lower case, without duplicates;
     * malformed entries are skipped.
     */
    public static function ParseList($Value)
    {
        $Result = array();
        if (!is_string($Value)) { return $Result; }
        foreach (explode(',', $Value) as $Entry) {
            $Entry = strtolower(trim($Entry));
            if (self::IsWellFormed($Entry) && !in_array($Entry, $Result, true)) { $Result[] = $Entry; }
        }
        return $Result;
    }

    /**
     * Meta value after merging further identities (order kept, primary stays first).
     */
    public static function MergeList($Value, $Identities)
    {
        return implode(',', self::ParseList((string)$Value . ',' . implode(',', (array)$Identities)));
    }

    /**
     * All identities of the user (primary first).
     */
    public static function GetAll($UserId)
    {
        return self::ParseList(get_user_meta(intval($UserId), self::MetaKey, true));
    }

    /**
     * Primary identity of the user ('' if none was created yet).
     */
    public static function Get($UserId)
    {
        $All = self::GetAll($UserId);
        if (empty($All)) { return ''; }
        return $All[0];
    }

    /**
     * Primary identity of the user, created on demand. An existing value is never overwritten.
     */
    public static function GetOrCreate($UserId)
    {
        $UserId = intval($UserId);
        if ($UserId <= 0) { return ''; }
        $Existing = self::Get($UserId);
        if ($Existing !== '') { return $Existing; }
        $NewIdentity = str_replace('-', '', strtolower(wp_generate_uuid4()));
        // unique=true: a concurrent request that created one first wins, its value is read back.
        add_user_meta($UserId, self::MetaKey, $NewIdentity, true);
        return self::Get($UserId);
    }

    /**
     * Digistore24 "custom" value of a checkout: exactly the bare primary identity.
     */
    public static function BuildCustom($Identity)
    {
        return (string)$Identity;
    }

    /**
     * Identity carried in a Digistore24 "custom" value ('' if the value is not exactly one
     * identity - e.g. the legacy guest format kps_<video>_a<0|1>).
     */
    public static function ExtractFromCustom($Custom)
    {
        if (!is_scalar($Custom)) { return ''; }
        $Custom = strtolower(trim((string)$Custom));
        if (!self::IsWellFormed($Custom)) { return ''; }
        return $Custom;
    }

    /**
     * Returns the id of the single user whose identity list contains the identity, 0 if there
     * is none. If several users carry it (e.g. after a faulty migration), 0 is returned and the
     * conflict is logged, so that no purchase is assigned to the wrong account.
     */
    public static function FindUserId($Identity)
    {
        $Identity = is_string($Identity) ? strtolower(trim($Identity)) : '';
        if (!self::IsWellFormed($Identity)) { return 0; }
        // The meta value is a list, so it is searched with LIKE and checked exactly afterwards.
        $Candidates = get_users(array(
            'meta_key' => self::MetaKey,
            'meta_value' => $Identity,
            'meta_compare' => 'LIKE',
            'number' => 10,
            'fields' => 'ID',
            'count_total' => false,
        ));
        $Owners = array();
        foreach ($Candidates as $Candidate) {
            if (in_array($Identity, self::GetAll(intval($Candidate)), true)) { $Owners[] = intval($Candidate); }
        }
        if (count($Owners) === 1) { return $Owners[0]; }
        if (count($Owners) > 1) {
            KornSW_PayedStreams_Logger::Log('WARNING', 'Kaufzuordnung', 'wpCustomerIdentity ist mehreren Benutzern zugeordnet – Kauf wird nicht über die Identität zugeordnet.', array('user_ids'=>$Owners));
        }
        return 0;
    }

    /**
     * True if the identity is contained in the identity list of the user.
     */
    public static function UserHasIdentity($UserId, $Identity)
    {
        $Identity = is_string($Identity) ? strtolower(trim($Identity)) : '';
        return $Identity !== '' && in_array($Identity, self::GetAll($UserId), true);
    }

    /**
     * Shared assignment rule of a purchase to a WordPress user:
     * 1. "custom" carries an identity listed for exactly one user -> that user (only);
     * 2. otherwise the user whose email equals the buyer email (case-insensitive, as before);
     * 3. otherwise 0.
     */
    public static function ResolveBuyerUserId($Custom, $BuyerEmail)
    {
        $IdentityUserId = self::FindUserId(self::ExtractFromCustom($Custom));
        if ($IdentityUserId > 0) { return $IdentityUserId; }
        $BuyerEmail = trim((string)$BuyerEmail);
        if ($BuyerEmail === '') { return 0; }
        $User = get_user_by('email', $BuyerEmail);
        if (!$User) { return 0; }
        return intval($User->ID);
    }
}
