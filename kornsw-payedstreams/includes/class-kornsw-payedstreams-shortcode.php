<?php
if (!defined('ABSPATH')) { exit; }

class KornSW_PayedStreams_Shortcode
{
    /** Query parameter of the Digistore24 thank-you page (configured in Digistore24). */
    const OrderParameter = 'digistoreorder';
    /** Query parameter of the media library that preselects the "Kauf <id>" filter (prefixed: 'order' is a WordPress query var). */
    const LibraryOrderParameter = 'kornsw_ps_order';

    private $Repository;
    private $Access;
    private $Offers;

    public function __construct($Repository)
    {
        $this->Repository = $Repository;
        $this->Access = new KornSW_PayedStreams_Access($Repository);
        $this->Offers = new KornSW_PayedStreams_Offers($Repository);
    }

    public function Register()
    {
        add_shortcode('kornsw_payedstreams', array($this, 'Render'));
        add_shortcode('payedstreams', array($this, 'Render'));
        add_shortcode('mystreampurchases', array($this, 'RenderPurchases'));
        add_shortcode('kornsw_payedstreams_order', array($this, 'RenderOrder'));
        add_action('wp_enqueue_scripts', array($this, 'RegisterAssets'));
        add_action('template_redirect', array($this, 'PreventCachingOfOrderPages'));
    }

    public function RegisterAssets()
    {
        wp_register_style('kornsw-payedstreams', KORNSW_PAYEDSTREAMS_URL . 'assets/css/frontend.css', array(), $this->GetAssetVersion('assets/css/frontend.css'));
        wp_register_script('kornsw-playerjs', 'https://playerjs.io/js/player.js', array(), null, true);
        wp_register_script('kornsw-payedstreams', KORNSW_PAYEDSTREAMS_URL . 'assets/js/frontend.js', array('kornsw-playerjs'), $this->GetAssetVersion('assets/js/frontend.js'), true);
    }

    /**
     * Cache-busting version of a frontend asset. KORNSW_PAYEDSTREAMS_VERSION is not raised on
     * every release, so the file modification time is appended to make browsers load changed files.
     */
    private function GetAssetVersion($RelativePath)
    {
        $FileName = KORNSW_PAYEDSTREAMS_PATH . $RelativePath;
        if (!file_exists($FileName)) { return KORNSW_PAYEDSTREAMS_VERSION; }
        return KORNSW_PAYEDSTREAMS_VERSION . '.' . filemtime($FileName);
    }

    /**
     * The thank-you page and the media library with a purchase filter render personalized
     * output, so page caches must not store them.
     */
    public function PreventCachingOfOrderPages()
    {
        if (!isset($_GET[self::OrderParameter]) && !isset($_GET[self::LibraryOrderParameter])) { return; }
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        nocache_headers();
    }

    /**
     * Hint shown before every purchase button, depending on how the purchase will be assigned:
     * logged-in users are assigned via wpCustomerIdentity (email may differ), guests are either
     * led through the login first or - if guest checkout is allowed - assigned via the email.
     */
    public static function GetSameEmailHintMarkup()
    {
        if (is_user_logged_in()) {
            return '<p class="kornsw-ps-email-hint">Ihre Kontodaten werden in das Bestellformular übernommen – Ihr Kauf wird automatisch Ihrem Konto hier zugeordnet.</p>';
        }
        if (KornSW_PayedStreams_Checkout::RequiresLogin()) {
            return '<p class="kornsw-ps-email-hint">Vor dem Kauf melden Sie sich kurz an bzw. registrieren sich – so wird Ihr Kauf automatisch Ihrem Konto zugeordnet.</p>';
        }
        return '<p class="kornsw-ps-email-hint"><strong>Wichtig:</strong> Bitte melden Sie sich vor dem Kauf hier an bzw. registrieren Sie sich und verwenden Sie beim Kauf dieselbe E-Mail-Adresse wie für Ihr Konto. Nur so kann Ihr Kauf automatisch freigeschaltet werden.</p>';
    }

    private function EnsureFrontendAssets()
    {
        wp_enqueue_style('kornsw-payedstreams');
        wp_enqueue_script('kornsw-payedstreams');
        wp_localize_script('kornsw-payedstreams', 'KornSWPayedStreams', array(
            'rest' => esc_url_raw(rest_url('kornsw-payedstreams/v1/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'loginUrl' => wp_login_url(),
            'memberUrl' => $this->GetMemberUrl(),
            'isLoggedIn' => is_user_logged_in() ? 1 : 0,
            // Only administrators see the manual "Preis aktualisieren" button (forces a live price).
            'canManage' => current_user_can('manage_kornsw_payedstreams') ? 1 : 0,
            // Base of the server-side checkout endpoint (KornSW_PayedStreams_Checkout).
            'checkoutBase' => home_url('/'),
            'messages' => array(
                'unavailable' => 'Video vorübergehend nicht verfügbar.',
                'notAllowed' => 'Für diesen Inhalt besteht aktuell keine Freischaltung.',
                // Nested on purpose: wp_localize_script() decodes HTML entities only of top-level values.
                'emailHint' => self::GetSameEmailHintMarkup(),
            ),
        ));
    }

    private function GetMemberUrl()
    {
        $Url = trim((string)get_option('kornsw_ps_member_registration_url', ''));
        if ($Url !== '') { return $Url; }
        if (get_option('users_can_register')) { return wp_registration_url(); }
        $CurrentUrl = get_permalink();
        return self::GetLoginUrl($CurrentUrl ? $CurrentUrl : '');
    }

    /**
     * Login URL for all "Einloggen" links of PayedStreams, returning to $ReturnUrl afterwards.
     * Setting kornsw_ps_login_target: 'auto' (default) uses the login page of the KornSW member
     * system (kmembers) if it is active - with onboarding deferred, because the visitor only wants
     * to get back to the purchased content - and the WordPress login otherwise; 'wordpress' always
     * uses wp-login.php.
     */
    public static function GetLoginUrl($ReturnUrl = '')
    {
        $ReturnUrl = (string)$ReturnUrl;
        if (get_option('kornsw_ps_login_target', 'auto') !== 'wordpress' && function_exists('kmembers')) {
            $Members = kmembers();
            if (is_object($Members) && isset($Members->auth) && is_object($Members->auth) && method_exists($Members->auth, 'login_url')) {
                $Url = (string)$Members->auth->login_url($ReturnUrl, '', '', true);
                if ($Url !== '') { return $Url; }
            }
        }
        return wp_login_url($ReturnUrl);
    }

    private function MaybeRefreshPurchases($UserId)
    {
        if (!$UserId) { return; }
        $LastSync = intval(get_user_meta($UserId, 'kornsw_ps_last_purchase_sync', true));
        if ($LastSync && time() - $LastSync <= 6 * HOUR_IN_SECONDS) { return; }
        $User = wp_get_current_user();
        try {
            (new KornSW_PayedStreams_Digistore_Client())->SyncUserPurchases($UserId, $User->user_email, $this->Repository);
            update_user_meta($UserId, 'kornsw_ps_last_purchase_sync', time());
        } catch (Exception $Ex) {
            KornSW_PayedStreams_Logger::Exception('Digistore24', $Ex, array('context'=>'frontend_cached_fallback','user_id'=>$UserId));
        }
    }

    public function Render($Attributes)
    {
        $this->EnsureFrontendAssets();
        $UserId = get_current_user_id();
        $this->MaybeRefreshPurchases($UserId);

        $Items = $this->Repository->GetVideos();
        $Cards = array();
        $RoleFilters = array();
        $ProductNames = array();
        $ProductRows = array();
        $ProductCardCounts = array();
        $ValidProductIds = $UserId ? array_flip($this->Repository->GetValidProductIdsForUser($UserId)) : array();
        $CurrentUser = $UserId ? wp_get_current_user() : null;
        $CurrentRoles = $CurrentUser ? (array)$CurrentUser->roles : array();
        global $wp_roles;

        foreach ($Items as $Item) {
            $Mappings = $this->Repository->GetMappingsForVideo($Item['external_id']);
            if (empty($Mappings)) { continue; }

            $Decision = $this->Access->CanView($Item['external_id'], $UserId);
            // Offer order: single-video products first, then bundles/subscriptions, each by smallest price.
            $Products = $this->Offers->SortProducts($this->Repository->GetProductsForVideo($Item['external_id']));
            $IsPlayable = $Item['source_type'] !== 'post';
            $Progress = ($UserId && $IsPlayable) ? $this->Repository->GetProgress($UserId, $Item['external_id']) : null;
            $MappedProducts = array();
            $MappedRoles = array();
            $HasManualGrant = false;
            $HasPurchasedProduct = false;

            foreach ($Mappings as $Mapping) {
                if ($Mapping['grant_type'] === 'product') {
                    $ProductId = (string)$Mapping['grant_key'];
                    $MappedProducts[] = $ProductId;
                    $ProductCardCounts[$ProductId] = isset($ProductCardCounts[$ProductId]) ? $ProductCardCounts[$ProductId] + 1 : 1;
                    if (isset($ValidProductIds[$ProductId])) { $HasPurchasedProduct = true; }
                }
                if ($Mapping['grant_type'] === 'user' && $UserId && (string)$Mapping['grant_key'] === (string)$UserId) { $HasManualGrant = true; }
                if ($Mapping['grant_type'] === 'role') {
                    $Role = (string)$Mapping['grant_key'];
                    $MappedRoles[] = $Role;
                    if (in_array($Role, $CurrentRoles, true)) {
                        $RoleName = isset($wp_roles->roles[$Role]['name']) ? translate_user_role($wp_roles->roles[$Role]['name']) : $Role;
                        $RoleFilters[$Role] = $RoleName;
                    }
                }
            }
            foreach ($Products as $Product) { $ProductNames[(string)$Product['external_id']] = $Product['name']; $ProductRows[(string)$Product['external_id']] = $Product; }

            // A role-only restriction is defined by the mappings themselves, not by whatever
            // product metadata happens to be returned for the content. This distinction is
            // important for anonymous visitors: role-only content must always show the member
            // login/registration dialog and must never fall through to the generic purchase
            // fallback.
            $HasMappedProducts = !empty($MappedProducts);
            $HasPurchaseOffer = !empty($Products);
            $IsRoleOnlyRestricted = !$Decision['allowed'] && !$HasPurchaseOffer && !empty($MappedRoles);
            if ($IsRoleOnlyRestricted && $UserId) {
                // Logged-in users who do not own the required role must not see role-only content at all.
                continue;
            }
            if (!$Decision['allowed'] && !$HasPurchaseOffer && !$IsRoleOnlyRestricted) {
                // No entitlement and no meaningful acquisition/member path: do not expose the card.
                continue;
            }

            $Cards[] = array(
                'video'=>$Item,
                'allowed'=>$Decision['allowed'],
                'reason'=>$Decision['reason'],
                'products'=>$Products,
                'progress'=>$Progress,
                'mapped_products'=>$MappedProducts,
                'mapped_roles'=>$MappedRoles,
                'playable'=>$IsPlayable,
                'purchased'=>$HasPurchasedProduct,
                'member_locked'=>$IsRoleOnlyRestricted,
                // "Kostenlose Inhalte": public content and content the user gets through an own
                // WordPress role or a manual user grant - also if it was purchased in addition.
                'free'=>$Decision['reason'] === 'public' || $HasManualGrant || count(array_intersect($MappedRoles, $CurrentRoles)) > 0,
                'has_purchase_offer'=>$HasPurchaseOffer,
            );
        }

        // Own tiles for bundles and subscriptions (visible products only): subscriptions with at least
        // one playable video, one-time products with at least two. Not purchased ones first.
        $BuyableTiles = array();
        $OwnedTiles = array();
        foreach ($this->Offers->SortProducts($this->Repository->GetProducts(true)) as $Product) {
            $ProductId = (string)$Product['external_id'];
            $Count = $this->Offers->GetVideoCount($ProductId);
            $Kind = $this->Offers->GetKind($Product);
            if ($Count < 1 || ($Kind !== KornSW_PayedStreams_Offers::KindSubscription && $Count < 2)) { continue; }
            $Tile = array('product'=>$Product, 'owned'=>isset($ValidProductIds[$ProductId]), 'count'=>$Count, 'kind'=>$Kind);
            if ($Tile['owned']) { $OwnedTiles[] = $Tile; } else { $BuyableTiles[] = $Tile; }
            $ProductRows[$ProductId] = $Product;
        }
        $ProductTiles = array_merge($BuyableTiles, $OwnedTiles);

        // Product entries of the filter: previous ones (products with several cards) plus every product
        // that has its own tile (a click on the tile selects it).
        $FilterProducts = array();
        foreach ($ProductCardCounts as $ProductId=>$Count) {
            if ($Count <= 1 || !isset($ProductNames[$ProductId])) { continue; }
            $FilterProducts[(string)$ProductId] = true;
        }
        foreach ($ProductTiles as $Tile) { $FilterProducts[(string)$Tile['product']['external_id']] = true; }

        // The cards keep the repository order: newest content first (content_date DESC).
        $Years = array();
        foreach ($Cards as $Card) {
            $Year = $this->GetContentYear($Card['video']);
            if ($Year !== '') { $Years[$Year] = true; }
        }
        krsort($Years, SORT_STRING);

        $DeepVideo = isset($_GET['video']) ? sanitize_text_field(wp_unslash($_GET['video'])) : '';
        $AutoPlay = isset($_GET['autoplay']) && wp_unslash($_GET['autoplay']) === '1';
        $SelectedVideo = '';
        if ($DeepVideo !== '') {
            foreach ($Cards as $Card) {
                if ($Card['video']['external_id'] === $DeepVideo && $Card['allowed'] && $Card['playable']) { $SelectedVideo = $DeepVideo; break; }
            }
        }

        // Optional purchase filter (link from the thank-you page). Only shown if the order
        // really belongs to the current user; without the parameter nothing changes.
        $OrderFilter = null;
        $LibraryOrderId = $UserId ? KornSW_PayedStreams_Order_Resolver::GetOrderIdFromRequest(self::LibraryOrderParameter) : '';
        if ($LibraryOrderId !== '') {
            $Resolution = (new KornSW_PayedStreams_Order_Resolver($this->Repository))->Resolve($LibraryOrderId, $UserId);
            if ($Resolution['state'] === KornSW_PayedStreams_Order_Resolver::StateOwned && !empty($Resolution['product_ids'])) {
                $OrderFilter = array('id'=>$LibraryOrderId, 'product_ids'=>$Resolution['product_ids']);
            }
        }

        wp_localize_script('kornsw-payedstreams', 'KornSWPayedStreamsPage', array(
            'deepVideo'=>$DeepVideo,
            'defaultVideo'=>$SelectedVideo,
            'autoplay'=>$AutoPlay ? 1 : 0,
        ));

        ob_start();
        echo '<div class="kornsw-ps-library ' . ($SelectedVideo !== '' ? 'has-player' : 'no-player') . '">';
        echo '<div class="kornsw-ps-layout">';
        echo '<div class="kornsw-ps-player-column"' . ($SelectedVideo === '' ? ' hidden' : '') . '><div class="kornsw-ps-player-shell"><div class="kornsw-ps-player-placeholder"><strong>Video wird geladen …</strong></div></div></div>';
        echo '<div class="kornsw-ps-media-column">';
        echo '<div class="kornsw-ps-toolbar"><div class="kornsw-ps-filter-group"><label>Ansicht <select class="kornsw-ps-filter">';
        echo '<option value="all">Alle Inhalte</option>';
        if ($OrderFilter !== null) {
            echo '<option value="order:' . esc_attr($OrderFilter['id']) . '" data-products="' . esc_attr(implode(',', $OrderFilter['product_ids'])) . '" selected>' . esc_html('Kauf ' . $OrderFilter['id']) . '</option>';
        }
        echo '<option value="mine">Meine Inhalte</option>';
        echo '<option value="purchased">Gekaufte Inhalte</option>';
        echo '<option value="free">Kostenlose Inhalte</option>';
        echo '<option value="continue">Weiterschauen</option>';
        echo '<option value="buyable">Kaufbare Inhalte</option>';
        echo '<option value="external">Außerhalb der Mediathek</option>';
        foreach ($RoleFilters as $Slug=>$Name) { echo '<option value="role:' . esc_attr($Slug) . '">' . esc_html($Name) . '</option>'; }
        foreach (array_keys($FilterProducts) as $ProductId) {
            $Product = $ProductRows[(string)$ProductId];
            $Suffix = $this->Offers->GetKind($Product) === KornSW_PayedStreams_Offers::KindSubscription ? ' (ABO)' : ' (Bundle)';
            echo '<option value="product:' . esc_attr($ProductId) . '">' . esc_html($Product['name'] . $Suffix) . '</option>';
        }
        if (!empty($Years)) {
            echo '<optgroup label="Jahr">';
            foreach (array_keys($Years) as $Year) { echo '<option value="year:' . esc_attr($Year) . '">' . esc_html('Jahr ' . $Year) . '</option>'; }
            echo '</optgroup>';
        }
        echo '</select></label>';
        // Quick buttons that set the filter (frontend.js shows them depending on the selected view).
        $HasFreeContent = false;
        $HasPurchases = !empty($OwnedTiles);
        foreach ($Cards as $Card) {
            if (!empty($Card['free'])) { $HasFreeContent = true; }
            if ($Card['purchased']) { $HasPurchases = true; }
        }
        echo '<span class="kornsw-ps-quick-views">';
        if ($HasFreeContent) { echo '<button type="button" class="kornsw-ps-quick-view" data-view="free" data-when="all">nur Kostenlose anzeigen</button>'; }
        if ($HasPurchases) { echo '<button type="button" class="kornsw-ps-quick-view" data-view="purchased" data-when="all">Meine gekauften</button>'; }
        echo '<button type="button" class="kornsw-ps-quick-view is-back" data-view="back" data-when="not-all" hidden>← zurück</button>';
        echo '</span></div>';
        echo '<label class="kornsw-ps-search-label">Suche <input type="search" class="kornsw-ps-search" placeholder="Titel durchsuchen …" autocomplete="off"></label>';
        if (is_user_logged_in()) { echo '<button type="button" class="kornsw-ps-purchases-open" title="Meine Käufe" aria-label="Meine Käufe">🛍️</button>'; } else { echo '<span class="kornsw-ps-login-warning-inline">Sie sind nicht eingeloggt und sehen daher keine gekauften Videos – <a href="' . esc_url($this->GetMemberUrl()) . '">hier anmelden</a>!</span>'; }
        echo '</div>';
        echo '<div class="kornsw-ps-product-bar" hidden></div>';
        echo '<div class="kornsw-ps-grid">';
        foreach ($ProductTiles as $Tile) { $this->RenderProductTile($Tile); }
        foreach ($Cards as $Card) { $this->RenderCard($Card); }
        echo '</div><p class="kornsw-ps-empty" hidden>Keine passenden Inhalte gefunden.</p></div></div>';
        if (is_user_logged_in()) {
            echo '<template class="kornsw-ps-purchases-template">' . $this->GetPurchasesMarkup($UserId, true) . '</template>';
        }
        echo '</div>';
        echo '<div class="kornsw-ps-modal" hidden><div class="kornsw-ps-modal-backdrop"></div><div class="kornsw-ps-modal-dialog" role="dialog" aria-modal="true"><div class="kornsw-ps-modal-content"></div></div></div>';
        return ob_get_clean();
    }

    public function RenderPurchases($Attributes)
    {
        $this->EnsureFrontendAssets();
        if (!is_user_logged_in()) {
            $Return = get_permalink();
            return '<div class="kornsw-ps-purchases"><p>Bitte einloggen, um Ihre gekauften Inhalte anzuzeigen.</p><p><a class="button" href="' . esc_url(self::GetLoginUrl($Return)) . '">Einloggen</a></p></div>';
        }
        $UserId = get_current_user_id();
        $this->MaybeRefreshPurchases($UserId);
        return $this->GetPurchasesMarkup($UserId, false);
    }

    /**
     * [kornsw_payedstreams_order] - for the Digistore24 thank-you page (?digistoreorder=<order id>).
     * Renders nothing without the parameter, so the page can also be opened without it.
     */
    public function RenderOrder($Attributes)
    {
        $OrderId = KornSW_PayedStreams_Order_Resolver::GetOrderIdFromRequest(self::OrderParameter);
        if ($OrderId === '') { return ''; }
        wp_enqueue_style('kornsw-payedstreams');

        $PageUrl = get_permalink();
        if (!$PageUrl) { $PageUrl = home_url('/'); }
        $ReturnUrl = add_query_arg(self::OrderParameter, $OrderId, $PageUrl);

        // Scenario 1: nobody logged in (e.g. opened days later from the Digistore24 confirmation mail).
        if (!is_user_logged_in()) {
            return '<div class="kornsw-ps-order is-login">'
                . '<p>Um Ihren Kauf ansehen zu können, melden Sie sich bitte hier auf der Seite erneut an.</p>'
                . '<p><a class="button button-primary" href="' . esc_url(self::GetLoginUrl($ReturnUrl)) . '">Jetzt einloggen</a></p>'
                . '</div>';
        }

        $UserId = get_current_user_id();
        $User = wp_get_current_user();
        $Resolver = new KornSW_PayedStreams_Order_Resolver($this->Repository);
        $Resolution = $Resolver->Resolve($OrderId, $UserId);

        if ($Resolution['state'] === KornSW_PayedStreams_Order_Resolver::StateUnavailable) {
            return '<div class="kornsw-ps-order is-unavailable">'
                . '<p>Ihr Kauf kann gerade nicht geprüft werden. Bitte laden Sie die Seite in einigen Minuten neu.</p>'
                . '<p><a class="button" href="' . esc_url($ReturnUrl) . '">Seite neu laden</a> <a class="button" href="' . esc_url($this->GetMediathekUrl()) . '">Zur Mediathek</a></p>'
                . '</div>';
        }

        // Scenario 3: logged in, but the order does not belong to this account. No order details are shown.
        if ($Resolution['state'] !== KornSW_PayedStreams_Order_Resolver::StateOwned) {
            return '<div class="kornsw-ps-order is-foreign">'
                . '<p><strong>Das gekaufte Video konnte Ihrem Benutzerkonto leider nicht zugeordnet werden</strong> (Bestellung ' . esc_html($OrderId) . ').</p>'
                . '<p>Bitte prüfen Sie, ob Sie beim Kauf dieselbe E-Mail-Adresse verwendet haben, mit der Sie hier angemeldet sind (<strong>' . esc_html($User->user_email) . '</strong>). '
                . 'Falls nicht – oder wenn Sie Fragen haben – schreiben Sie uns einfach über das Kontaktformular. Wir kümmern uns umgehend darum.</p>'
                . '<p><a class="button" href="' . esc_url(wp_logout_url(self::GetLoginUrl($ReturnUrl))) . '">Jetzt als anderer Benutzer einloggen</a></p>'
                . '</div>';
        }

        // Scenario 2: the order belongs to the user.
        $Resolver->EnsureEntitlements($UserId, (string)$User->user_email, $Resolution['product_ids'], $OrderId);
        $Items = $this->Repository->GetVideosForProducts($Resolution['product_ids']);
        if (empty($Items)) {
            return '<div class="kornsw-ps-order is-owned">'
                . '<p>Ihr Kauf ist freigeschaltet.</p>'
                . '<p><a class="button button-primary" href="' . esc_url($this->GetMediathekUrl()) . '">Zur Mediathek</a></p>'
                . '</div>';
        }

        $AllowedItems = array();
        foreach ($Items as $Item) {
            $Decision = $this->Access->CanView($Item['external_id'], $UserId);
            if ($Decision['allowed']) { $AllowedItems[] = $Item; }
        }
        if (empty($AllowedItems)) {
            return '<div class="kornsw-ps-order is-pending">'
                . '<p>Ihr Kauf wird noch verarbeitet. Bitte laden Sie die Seite in einigen Minuten neu.</p>'
                . '<p><a class="button" href="' . esc_url($ReturnUrl) . '">Seite neu laden</a></p>'
                . '</div>';
        }

        $First = $AllowedItems[0];
        $Title = $this->StripMediaExtension($First['title']);
        ob_start();
        if (count($AllowedItems) === 1) {
            // Variant A: exactly one content - play it directly in the media library.
            if ($First['source_type'] === 'post') {
                $Target = (string)$First['post_url'];
                $Label = 'Jetzt ansehen';
            } else {
                $Target = add_query_arg(array('video'=>$First['external_id'], 'autoplay'=>'1'), $this->GetMediathekUrl());
                $Label = 'Jetzt in Mediathek abspielen';
            }
            echo '<div class="kornsw-ps-order is-owned is-single">';
            echo '<a class="kornsw-ps-order-thumb" href="' . esc_url($Target) . '">' . $this->GetOrderThumbMarkup($First) . '</a>';
            echo '<p class="kornsw-ps-order-title"><strong>' . esc_html($Title) . '</strong></p>';
            echo '<p><a class="button button-primary" href="' . esc_url($Target) . '">' . esc_html($Label) . '</a></p>';
            echo '</div>';
        } else {
            // Variant B: several contents - show a stack and open the media library filtered to this purchase.
            $Target = add_query_arg(self::LibraryOrderParameter, $OrderId, $this->GetMediathekUrl());
            echo '<div class="kornsw-ps-order is-owned is-multiple">';
            echo '<div class="kornsw-ps-order-stack"><a class="kornsw-ps-order-thumb" href="' . esc_url($Target) . '">' . $this->GetOrderThumbMarkup($First) . '<span class="kornsw-ps-order-count">' . esc_html(count($AllowedItems) . ' Videos') . '</span></a></div>';
            echo '<p class="kornsw-ps-order-title"><strong>' . esc_html($Title) . '</strong><span>' . esc_html('und ' . (count($AllowedItems) - 1) . ' weitere') . '</span></p>';
            echo '<p><a class="button button-primary" href="' . esc_url($Target) . '">Enthaltene Videos anzeigen</a></p>';
            echo '</div>';
        }
        return ob_get_clean();
    }

    private function GetOrderThumbMarkup($Video)
    {
        if (!empty($Video['thumbnail_url'])) { return '<img loading="lazy" src="' . esc_url($Video['thumbnail_url']) . '" alt="">'; }
        return '<span class="kornsw-ps-thumb-fallback">' . ($Video['source_type'] === 'post' ? '↗' : '▶') . '</span>';
    }

    private function GetMediathekUrl()
    {
        $Url = trim((string)get_option('kornsw_ps_mediathek_url', ''));
        if ($Url === '') { return home_url('/'); }
        return $Url;
    }

    private function GetPurchasesMarkup($UserId, $Compact)
    {
        $Rows = $this->Repository->GetEntitlementsForUser($UserId);
        ob_start();
        echo '<div class="kornsw-ps-purchases' . ($Compact ? ' is-compact' : '') . '">';
        echo '<div class="kornsw-ps-purchases-head"><h3>Meine Käufe</h3><button type="button" class="button kornsw-ps-refresh-purchases">Aktualisieren</button></div>';
        if (empty($Rows)) {
            echo '<p>Für diesen Account sind derzeit keine Käufe hinterlegt.</p>';
        } else {
            echo '<div class="kornsw-ps-purchase-list">';
            foreach ($Rows as $Row) {
                $IsCurrentlyValid = intval($Row['is_valid']) === 1 && (empty($Row['valid_until']) || strtotime($Row['valid_until'] . ' UTC') >= time());
                $Name = trim((string)$Row['product_name']) !== '' ? $Row['product_name'] : ('Produkt #' . $Row['product_external_id']);
                echo '<div class="kornsw-ps-purchase-row ' . ($IsCurrentlyValid ? 'is-valid' : 'is-invalid') . '">';
                echo '<div><strong>' . esc_html($Name) . '</strong><span>Produkt #' . esc_html($Row['product_external_id']) . '</span></div>';
                echo '<div class="kornsw-ps-purchase-status"><strong>' . ($IsCurrentlyValid ? '✓ gültig' : 'nicht gültig') . '</strong>';
                if (!empty($Row['valid_until'])) { echo '<span>bis ' . esc_html(wp_date('d.m.Y', strtotime($Row['valid_until'] . ' UTC'))) . '</span>'; }
                if (!empty($Row['source_status'])) { echo '<span>Status: ' . esc_html($Row['source_status']) . '</span>'; }
                echo '</div></div>';
            }
            echo '</div>';
        }
        echo '</div>';
        return ob_get_clean();
    }

    private function RenderCard($Card)
    {
        $V = $Card['video'];
        $Allowed = $Card['allowed'];
        $Progress = $Card['progress'];
        $Continue = $Progress && intval($Progress['completed']) === 0 && (!empty($Progress['last_viewed_at']) || intval($Progress['last_position_seconds']) > 0 || floatval($Progress['progress_percent']) > 0);
        $Classes = array('kornsw-ps-card', $Allowed ? 'is-accessible' : 'is-buyable');
        if (!empty($Card['free'])) { $Classes[] = 'is-free'; }
        if ($Card['purchased']) { $Classes[] = 'is-purchased'; }
        if ($Continue) { $Classes[] = 'has-progress'; }
        if ($V['source_type'] === 'post') { $Classes[] = 'is-post'; }
        if (!empty($Card['member_locked'])) { $Classes[] = 'is-member-locked-card'; }
        $Attrs = array(
            'data-video'=>$V['external_id'],
            'data-allowed'=>$Allowed ? '1' : '0',
            'data-reason'=>$Card['reason'],
            'data-products'=>implode(',', $Card['mapped_products']),
            'data-roles'=>implode(',', $Card['mapped_roles']),
            'data-progress'=>$Progress ? floatval($Progress['progress_percent']) : 0,
            'data-source'=>$V['source_type'],
            'data-target'=>$V['post_url'],
            'data-member-locked'=>!empty($Card['member_locked']) ? '1' : '0',
            'data-title'=>$this->StripMediaExtension($V['title']),
            'data-year'=>$this->GetContentYear($V),
            'data-access-mode'=>!empty($Card['member_locked']) ? 'member-login' : ($Allowed ? 'play' : (!empty($Card['has_purchase_offer']) ? 'purchase' : 'none')),
        );
        $Title = $this->StripMediaExtension($V['title']);

        echo '<article class="' . esc_attr(implode(' ', $Classes)) . '"';
        foreach ($Attrs as $Key=>$Value) { echo ' ' . esc_attr($Key) . '="' . esc_attr($Value) . '"'; }
        echo '><button type="button" class="kornsw-ps-card-action"><div class="kornsw-ps-thumb">';
        if ($V['thumbnail_url']) { echo '<img loading="lazy" src="' . esc_url($V['thumbnail_url']) . '" alt="">'; }
        else { echo '<div class="kornsw-ps-thumb-fallback">' . ($V['source_type'] === 'post' ? '↗' : '▶') . '</div>'; }
        if ($V['source_type'] === 'post') { echo '<span class="kornsw-ps-external-overlay">↗ Außerhalb der Mediathek</span>'; }
        if (!empty($Card['member_locked'])) { echo '<span class="kornsw-ps-badge is-member-locked" title="Nur für Mitglieder" aria-label="Nur für Mitglieder"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M17 8h-1V6a4 4 0 0 0-8 0v2H7a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-9a2 2 0 0 0-2-2Zm-7-2a2 2 0 0 1 4 0v2h-4V6Zm7 13H7v-9h10v9Z"/></svg></span>'; }
        elseif (!$Allowed && !empty($Card['has_purchase_offer'])) { echo '<span class="kornsw-ps-badge is-buy" title="Kaufbar">🛒</span>'; }
        elseif ($Card['purchased']) { echo '<span class="kornsw-ps-badge is-purchased" title="Gekauft">🛒<i>✓</i></span>'; }
        elseif ($Card['reason'] === 'role') { echo '<span class="kornsw-ps-badge is-community" title="Community-Inhalt">👥</span>'; }
        // Public/free videos intentionally have no status icon. External posts retain their text overlay above.
        if ($Progress && floatval($Progress['progress_percent']) > 0) { echo '<span class="kornsw-ps-progress"><i style="width:' . esc_attr(min(100, floatval($Progress['progress_percent']))) . '%"></i></span>'; }
        echo '</div><div class="kornsw-ps-card-body"><strong>' . esc_html($Title) . '</strong>';
        $ContentDate = $this->FormatContentDate($V);
        if ($ContentDate !== '') { echo '<span class="kornsw-ps-card-date">' . esc_html($ContentDate) . '</span>'; }
        if ($V['duration_seconds']) { echo '<span>' . esc_html('Länge: ' . $this->FormatDuration($V['duration_seconds'])) . '</span>'; }
        elseif ($V['source_type'] === 'post') { echo '<span>Außerhalb der Mediathek öffnen ↗</span>'; }
        if (!$Allowed) { echo $this->GetCardPriceMarkup($Card['products']); }
        echo '</div></button><script type="application/json" class="kornsw-ps-products-json">' . wp_json_encode(array_map(array($this, 'PublicProduct'), $Card['products']), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) . '</script></article>';
    }

    /**
     * Tile of a bundle or subscription: mosaic of up to 16 thumbnails of the contained playable
     * videos with a counter. Shown in "Alle Inhalte", "Kaufbare Inhalte" (not purchased) and
     * "Gekaufte Inhalte" (purchased); a click selects the product in the filter (frontend.js).
     */
    private function RenderProductTile($Tile)
    {
        $Product = $Tile['product'];
        $ProductId = (string)$Product['external_id'];
        $Count = intval($Tile['count']);
        $Videos = array();
        foreach ($this->Repository->GetVideosForProducts(array($ProductId)) as $Video) {
            if ($Video['source_type'] === 'post') { continue; }
            $Videos[] = $Video;
            if (count($Videos) >= 16) { break; }
        }
        $Grid = 4;
        if ($Count <= 4) { $Grid = 2; } elseif ($Count <= 9) { $Grid = 3; }

        $Classes = array('kornsw-ps-card', 'kornsw-ps-product-card', $Tile['owned'] ? 'is-owned-product' : 'is-buyable-product');
        echo '<article class="' . esc_attr(implode(' ', $Classes)) . '" data-product-card="' . esc_attr($ProductId) . '" data-owned="' . ($Tile['owned'] ? '1' : '0') . '" data-title="' . esc_attr($Product['name']) . '">';
        echo '<button type="button" class="kornsw-ps-card-action"><div class="kornsw-ps-thumb kornsw-ps-mosaic is-grid-' . intval($Grid) . '">';
        for ($Index = 0; $Index < $Grid * $Grid; $Index++) {
            if (isset($Videos[$Index]) && $Videos[$Index]['thumbnail_url']) { echo '<img loading="lazy" src="' . esc_url($Videos[$Index]['thumbnail_url']) . '" alt="">'; }
            else { echo '<span class="kornsw-ps-mosaic-cell"></span>'; }
        }
        echo '<span class="kornsw-ps-mosaic-count">' . esc_html($Count === 1 ? '1 Video' : $Count . ' Videos') . '</span>';
        if ($Tile['owned']) { echo '<span class="kornsw-ps-badge is-purchased" title="Gekauft">🛒<i>✓</i></span>'; }
        echo '</div><div class="kornsw-ps-card-body"><strong>' . esc_html($Product['name']) . '</strong>';
        if (!$Tile['owned']) { echo $this->GetCardPriceMarkup(array($Product)); }
        $Public = $this->PublicProduct($Product);
        // Purchase bar of a not purchased bundle or subscription: total value of the single purchases
        // (only if complete; for subscriptions shown as "aktueller" value, because it changes).
        $Public['bundle_value'] = '';
        if (!$Tile['owned']) { $Public['bundle_value'] = $this->Offers->GetBundleSingleValueText($ProductId); }
        echo '</div></button><script type="application/json" class="kornsw-ps-product-json">' . wp_json_encode($Public, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) . '</script></article>';
    }

    /**
     * Price on a card (see Offers::GetCardPriceLines()), one line per entry; '' if no price is known.
     */
    private function GetCardPriceMarkup($Products)
    {
        $Lines = $this->Offers->GetCardPriceLines($Products);
        if (empty($Lines)) { return ''; }
        return '<span class="kornsw-ps-card-price">' . implode('<br>', array_map('esc_html', $Lines)) . '</span>';
    }

    public function PublicProduct($Product)
    {
        return $this->Offers->PublicProduct($Product);
    }

    /**
     * Returns the content date (UTC in the database) as unix timestamp, or 0 if unknown.
     */
    private function GetContentTimestamp($Video)
    {
        if (empty($Video['content_date'])) { return 0; }
        $Timestamp = strtotime($Video['content_date'] . ' UTC');
        if ($Timestamp === false) { return 0; }
        return $Timestamp;
    }

    /**
     * Year of the content date in the site's time zone ('' if unknown) - used by the year filter.
     */
    private function GetContentYear($Video)
    {
        $Timestamp = $this->GetContentTimestamp($Video);
        if ($Timestamp === 0) { return ''; }
        return (string)wp_date('Y', $Timestamp);
    }

    private function FormatContentDate($Video)
    {
        $Timestamp = $this->GetContentTimestamp($Video);
        if ($Timestamp === 0) { return ''; }
        return (string)wp_date('d.m.Y', $Timestamp);
    }

    private function StripMediaExtension($Text)
    {
        return preg_replace('/\.(mp4|m4v|mov|webm|avi|mkv|wmv|mpeg|mpg)\s*$/i', '', trim((string)$Text));
    }

    private function FormatDuration($Seconds)
    {
        $Seconds = intval($Seconds);
        return sprintf('%d:%02d', floor($Seconds / 60), $Seconds % 60);
    }
}
