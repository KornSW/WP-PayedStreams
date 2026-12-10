<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Server-side checkout entry: every "Kaufen" button of PayedStreams points to
 * ?kornsw_ps_checkout=<product id> instead of directly to Digistore24.
 *
 * - Guest + setting "Käufe nur für angemeldete Benutzer" (default on): login first (central
 *   login URL incl. KornSW member system), then back to this endpoint and on to Digistore24.
 * - Guest + setting off: unchanged guest checkout (custom = kps_<video>_a<0|1>).
 * - Logged-in user: check whether the product is already owned (interstitial page), otherwise
 *   redirect to the order form prefilled with email / first name / last name from the WordPress
 *   profile and custom = the bare primary wpCustomerIdentity (skill wp-customer-identity).
 *
 * The target URL is built only from the locally stored product, never from request data,
 * so the endpoint cannot be abused as an open redirect.
 */
class KornSW_PayedStreams_Checkout
{
    const Parameter = 'kornsw_ps_checkout';
    const VideoParameter = 'kornsw_ps_video';
    const AutoPlayParameter = 'kornsw_ps_autoplay';
    const ReturnParameter = 'kornsw_ps_return_to';
    const ConfirmParameter = 'kornsw_ps_confirm';
    const RequiresLoginOption = 'kornsw_ps_checkout_requires_login';

    private $Repository;

    public function __construct($Repository)
    {
        $this->Repository = $Repository;
    }

    public function Register()
    {
        add_action('template_redirect', array($this, 'Handle'), 5);
    }

    /**
     * URL of the checkout endpoint for a product. $VideoId / $AutoPlay are the return context
     * of the media library, $ReturnUrl the page the purchase was started from (both optional).
     */
    public static function GetCheckoutUrl($ProductId, $VideoId = '', $AutoPlay = false, $ReturnUrl = '')
    {
        $Arguments = array(self::Parameter => rawurlencode((string)$ProductId));
        if ($VideoId !== '') { $Arguments[self::VideoParameter] = rawurlencode((string)$VideoId); }
        if ($AutoPlay) { $Arguments[self::AutoPlayParameter] = '1'; }
        if ($ReturnUrl !== '') { $Arguments[self::ReturnParameter] = rawurlencode((string)$ReturnUrl); }
        return add_query_arg($Arguments, home_url('/'));
    }

    public static function RequiresLogin()
    {
        return get_option(self::RequiresLoginOption, '1') !== '0';
    }

    public function Handle()
    {
        if (!isset($_GET[self::Parameter]) || !is_string($_GET[self::Parameter])) { return; }
        nocache_headers();
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }

        $ProductId = sanitize_text_field(wp_unslash($_GET[self::Parameter]));
        $Product = $ProductId !== '' ? $this->Repository->GetProduct($ProductId) : null;
        if (!$Product || intval($Product['visible']) !== 1) {
            wp_safe_redirect($this->GetMediathekUrl());
            exit;
        }
        $VideoId = '';
        if (isset($_GET[self::VideoParameter]) && is_string($_GET[self::VideoParameter]) && preg_match('/^[A-Za-z0-9\-]{1,100}$/', wp_unslash($_GET[self::VideoParameter]))) {
            $VideoId = wp_unslash($_GET[self::VideoParameter]);
        }
        $AutoPlay = isset($_GET[self::AutoPlayParameter]) && wp_unslash($_GET[self::AutoPlayParameter]) === '1';
        $ReturnUrl = '';
        if (isset($_GET[self::ReturnParameter]) && is_string($_GET[self::ReturnParameter])) {
            $ReturnUrl = (string)wp_validate_redirect(esc_url_raw(wp_unslash($_GET[self::ReturnParameter])), '');
        }
        $SelfUrl = self::GetCheckoutUrl($ProductId, $VideoId, $AutoPlay, $ReturnUrl);
        $Client = new KornSW_PayedStreams_Digistore_Client();
        $OrderFormUrl = $Client->NormalizeCheckoutUrl($Product['checkout_url'], $Product['external_id']);

        if (!is_user_logged_in()) {
            if (self::RequiresLogin()) {
                wp_safe_redirect(KornSW_PayedStreams_Shortcode::GetLoginUrl($SelfUrl));
                exit;
            }
            // Unchanged guest checkout: return context in "custom" as before.
            if ($VideoId !== '') {
                $OrderFormUrl = add_query_arg('custom', rawurlencode('kps_' . str_replace('-', '_', $VideoId) . '_a' . ($AutoPlay ? '1' : '0')), $OrderFormUrl);
            }
            wp_redirect($OrderFormUrl);
            exit;
        }

        $UserId = get_current_user_id();
        $User = wp_get_current_user();
        $IsConfirmed = isset($_GET[self::ConfirmParameter]) && wp_unslash($_GET[self::ConfirmParameter]) === '1';
        if (!$IsConfirmed && $this->UserOwnsProduct($UserId, (string)$User->user_email, $ProductId)) {
            $this->RenderAlreadyOwned($Product, $VideoId, $ReturnUrl, add_query_arg(self::ConfirmParameter, '1', $SelfUrl));
            exit;
        }

        $Identity = KornSW_PayedStreams_Customer_Identity::GetOrCreate($UserId);

        // Return context for ?kornsw_ps_return=1 (custom now carries the identity instead).
        $ReturnVideoId = $VideoId !== '' ? $VideoId : $this->Repository->GetFirstPlayableVideoIdForProduct($ProductId);
        if ($ReturnVideoId !== '') {
            update_user_meta($UserId, 'kornsw_ps_pending_return_video', $ReturnVideoId);
            update_user_meta($UserId, 'kornsw_ps_pending_return_product', $ProductId);
            update_user_meta($UserId, 'kornsw_ps_pending_return_autoplay', $AutoPlay ? '1' : '0');
            update_user_meta($UserId, 'kornsw_ps_pending_return_at', time());
        }

        // Prefill from the WordPress profile (server-side only, never from request data).
        $Prefill = array(
            'email' => (string)$User->user_email,
            'first_name' => trim((string)$User->first_name),
            'last_name' => trim((string)$User->last_name),
        );
        $Arguments = array();
        foreach ($Prefill as $Key => $Value) {
            if ($Value !== '') { $Arguments[$Key] = rawurlencode($Value); }
        }
        if ($Identity !== '') { $Arguments['custom'] = rawurlencode(KornSW_PayedStreams_Customer_Identity::BuildCustom($Identity)); }
        wp_redirect(add_query_arg($Arguments, $OrderFormUrl));
        exit;
    }

    /**
     * Owned = valid entitlement for the product. If not, the purchases are synchronized once
     * (throttled to once per minute), because the user may just have logged in.
     */
    private function UserOwnsProduct($UserId, $Email, $ProductId)
    {
        if (in_array((string)$ProductId, $this->Repository->GetValidProductIdsForUser($UserId), true)) { return true; }
        $LastSync = intval(get_user_meta($UserId, 'kornsw_ps_last_purchase_sync', true));
        if ($LastSync && time() - $LastSync < MINUTE_IN_SECONDS) { return false; }
        try {
            (new KornSW_PayedStreams_Digistore_Client())->SyncUserPurchases($UserId, $Email, $this->Repository);
            update_user_meta($UserId, 'kornsw_ps_last_purchase_sync', time());
        } catch (Exception $Ex) {
            KornSW_PayedStreams_Logger::Exception('Digistore24', $Ex, array('context'=>'checkout_owned_check','user_id'=>$UserId));
            return false;
        }
        return in_array((string)$ProductId, $this->Repository->GetValidProductIdsForUser($UserId), true);
    }

    private function RenderAlreadyOwned($Product, $VideoId, $ReturnUrl, $ConfirmUrl)
    {
        $PlayVideoId = $VideoId !== '' ? $VideoId : $this->Repository->GetFirstPlayableVideoIdForProduct((string)$Product['external_id']);
        $MediathekUrl = $this->GetMediathekUrl();
        if ($PlayVideoId !== '') { $MediathekUrl = add_query_arg(array('video'=>$PlayVideoId, 'autoplay'=>'1'), $MediathekUrl); }
        $Html = '<h1>Sie besitzen dieses Produkt bereits</h1>'
            . '<p><strong>' . esc_html($Product['name']) . '</strong> ist für Ihr Konto bereits freigeschaltet.</p>'
            . '<p><a class="button button-primary" href="' . esc_url($MediathekUrl) . '">Zur Mediathek</a>';
        if ($ReturnUrl !== '') { $Html .= ' <a class="button" href="' . esc_url($ReturnUrl) . '">Zurück</a>'; }
        $Html .= '</p><p style="margin-top:2em;font-size:.9em"><a href="' . esc_url($ConfirmUrl) . '">Trotzdem erneut kaufen</a></p>';
        wp_die($Html, 'Bereits gekauft', array('response'=>200, 'back_link'=>false));
    }

    private function GetMediathekUrl()
    {
        $Url = trim((string)get_option('kornsw_ps_mediathek_url', ''));
        if ($Url === '') { return home_url('/'); }
        return $Url;
    }
}
