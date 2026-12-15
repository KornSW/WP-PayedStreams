<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Presentation of purchase offers (Digistore24 products), shared by the purchase dialog,
 * the bundle/subscription tiles of the media library and product-protected pages:
 * - kind (one-time purchase / subscription) from the cached payment plans,
 * - badge (single video / bundle / subscription),
 * - smallest possible price ("ab ..."), plan texts and the order of the offers.
 */
class KornSW_PayedStreams_Offers
{
    const KindOnce = 'once';
    const KindSubscription = 'subscription';

    const BadgeSingle = 'single';
    const BadgeBundle = 'bundle';
    const BadgeSubscription = 'abo';

    private $Repository;
    private $VideoCounts = array();
    private $PlanCache = array();

    public function __construct($Repository)
    {
        $this->Repository = $Repository;
    }

    /**
     * Active payment plans that carry at least one amount.
     */
    public function GetActivePlans($Product)
    {
        $ProductId = (string)$Product['external_id'];
        if (!isset($this->PlanCache[$ProductId])) {
            $Plans = array();
            foreach ($this->Repository->GetPaymentPlans($ProductId) as $Plan) {
                if (!is_array($Plan) || empty($Plan['is_active'])) { continue; }
                if (!$this->IsPositive($Plan, 'first_amount') && !$this->IsPositive($Plan, 'other_amounts')) { continue; }
                $Plans[] = $Plan;
            }
            $this->PlanCache[$ProductId] = $Plans;
        }
        return $this->PlanCache[$ProductId];
    }

    /**
     * Subscription = at least one active plan without end (number_of_installments = 0).
     * Without usable plans, the billing type of the product data decides (previous behaviour).
     */
    public function GetKind($Product)
    {
        $Plans = $this->GetActivePlans($Product);
        foreach ($Plans as $Plan) {
            if ($Plan['number_of_installments'] === 0) { return self::KindSubscription; }
        }
        if (empty($Plans)) {
            $Raw = json_decode((string)$Product['raw_json'], true);
            if (is_array($Raw)) {
                foreach (array('billing_type','payment_type') as $Key) {
                    if (isset($Raw[$Key]) && strtolower((string)$Raw[$Key]) === 'subscription') { return self::KindSubscription; }
                }
            }
        }
        return self::KindOnce;
    }

    public function GetVideoCount($ProductId)
    {
        $ProductId = (string)$ProductId;
        if (!isset($this->VideoCounts[$ProductId])) {
            $this->VideoCounts[$ProductId] = $this->Repository->GetPlayableVideoCountForProduct($ProductId);
        }
        return $this->VideoCounts[$ProductId];
    }

    /**
     * single = one-time purchase of (at most) one video, bundle = one-time purchase of several videos,
     * abo = subscription (independent of the number of videos).
     */
    public function GetBadge($Product)
    {
        if ($this->GetKind($Product) === self::KindSubscription) { return self::BadgeSubscription; }
        if ($this->GetVideoCount($Product['external_id']) >= 2) { return self::BadgeBundle; }
        return self::BadgeSingle;
    }

    /**
     * Smallest number a buyer can see for this product: array('amount'=>float|null, 'text'=>string).
     * Considers every amount of every active plan (first and following payments) - with interval,
     * e.g. "9,90 € / Monat". Without plans: the cached product price.
     */
    public function GetMinPrice($Product)
    {
        $Best = null;
        foreach ($this->GetActivePlans($Product) as $Plan) {
            $Installments = $Plan['number_of_installments'];
            if ($this->IsPositive($Plan, 'first_amount')) {
                $Suffix = $Installments === 1 ? '' : $this->FormatPer($Plan['first_billing_interval'] !== '' ? $Plan['first_billing_interval'] : $Plan['other_billing_intervals']);
                $Best = $this->Smaller($Best, (float)$Plan['first_amount'], $Plan['currency'], $Suffix);
            }
            if ($Installments !== 1 && $this->IsPositive($Plan, 'other_amounts')) {
                $Best = $this->Smaller($Best, (float)$Plan['other_amounts'], $Plan['currency'], $this->FormatPer($Plan['other_billing_intervals']));
            }
        }
        if ($Best !== null) { return $Best; }
        $Display = trim((string)$Product['price_display']);
        $Amount = isset($Product['price_amount']) && is_numeric($Product['price_amount']) && floatval($Product['price_amount']) > 0 ? floatval($Product['price_amount']) : null;
        if ($Display === '' && $Amount !== null) { $Display = $this->FormatAmount($Amount, (string)$Product['currency']); }
        return array('amount'=>$Amount, 'text'=>$Display);
    }

    /**
     * Readable texts of the active plans, e.g. "9,90 € / Monat", "3 Raten à 39,00 € (je Monat)".
     * Shown "oder"-separated; the plan itself is always chosen in the Digistore24 order form.
     */
    public function GetPlanTexts($Product)
    {
        $Texts = array();
        foreach ($this->GetActivePlans($Product) as $Plan) {
            $Text = $this->FormatPlan($Plan);
            if ($Text !== '' && !in_array($Text, $Texts, true)) { $Texts[] = $Text; }
        }
        return $Texts;
    }

    /**
     * Order of the offers: single-video products first, then bundles and subscriptions;
     * within each group by smallest price ascending (unknown price last), then "Empfehlung"
     * (featured), then the previous order (sort_order, name).
     */
    public function SortProducts($Products)
    {
        $Keyed = array();
        foreach (array_values((array)$Products) as $Index => $Product) {
            $Price = $this->GetMinPrice($Product);
            $Keyed[] = array(
                'group'=>$this->GetBadge($Product) === self::BadgeSingle ? 0 : 1,
                'unknown'=>$Price['amount'] === null ? 1 : 0,
                'amount'=>$Price['amount'] === null ? 0.0 : (float)$Price['amount'],
                'featured'=>intval($Product['featured']) === 1 ? 0 : 1,
                'index'=>$Index,
                'product'=>$Product,
            );
        }
        usort($Keyed, function ($A, $B) {
            foreach (array('group','unknown','amount','featured','index') as $Key) {
                if ($A[$Key] < $B[$Key]) { return -1; }
                if ($A[$Key] > $B[$Key]) { return 1; }
            }
            return 0;
        });
        return array_map(function ($Entry) { return $Entry['product']; }, $Keyed);
    }

    /**
     * "ab"-price of several products (smallest amount wins). Products without a known amount
     * are ignored; if none has one, the first non-empty price text is used (previous behaviour).
     */
    public function GetLowestPriceText($Products)
    {
        $Best = null;
        $Fallback = '';
        foreach ((array)$Products as $Product) {
            $Price = $this->GetMinPrice($Product);
            if ($Price['amount'] !== null && ($Best === null || $Price['amount'] < $Best['amount'])) { $Best = $Price; }
            if ($Fallback === '' && $Price['text'] !== '') { $Fallback = $Price['text']; }
        }
        return $Best !== null ? $Best['text'] : $Fallback;
    }

    /**
     * Public representation (purchase dialog JSON and REST product/<id>). The fields of the
     * previous format stay unchanged; kind, badge, video_count, price_from and plans are added.
     */
    public function PublicProduct($Product)
    {
        $Description = trim((string)$Product['description_override']) !== '' ? $Product['description_override'] : $Product['description'];
        $Checkout = (new KornSW_PayedStreams_Digistore_Client())->NormalizeCheckoutUrl($Product['checkout_url'], $Product['external_id']);
        $Price = $this->GetMinPrice($Product);
        return array(
            'id'=>$Product['external_id'],
            'name'=>$Product['name'],
            'description'=>wp_strip_all_tags($Description),
            'price'=>$Product['price_display'],
            'checkout_url'=>$Checkout,
            'featured'=>intval($Product['featured']) === 1,
            'kind'=>$this->GetKind($Product),
            'badge'=>$this->GetBadge($Product),
            'video_count'=>$this->GetVideoCount($Product['external_id']),
            'price_from'=>$Price['text'],
            'plans'=>$this->GetPlanTexts($Product),
        );
    }

    public static function GetBadgeLabel($Badge)
    {
        if ($Badge === self::BadgeSubscription) { return 'via ABO'; }
        if ($Badge === self::BadgeBundle) { return 'Bundle (mehrere Videos)'; }
        return 'nur dieses Video';
    }

    public function FormatAmount($Amount, $Currency)
    {
        $Currency = strtoupper(trim((string)$Currency));
        $Text = number_format((float)$Amount, 2, ',', '.');
        if ($Currency === '' || $Currency === 'EUR') { return $Text . ' €'; }
        return $Text . ' ' . $Currency;
    }

    private function FormatPlan($Plan)
    {
        $Currency = (string)$Plan['currency'];
        $First = $this->IsPositive($Plan, 'first_amount') ? (float)$Plan['first_amount'] : null;
        $Other = $this->IsPositive($Plan, 'other_amounts') ? (float)$Plan['other_amounts'] : null;
        $Installments = $Plan['number_of_installments'];
        $Interval = $Plan['other_billing_intervals'] !== '' ? $Plan['other_billing_intervals'] : $Plan['first_billing_interval'];
        $Per = $this->FormatPer($Interval);
        $Text = '';
        if ($Installments === 1 || ($Other === null && $Installments === null)) {
            $Text = $this->FormatAmount($First !== null ? $First : $Other, $Currency) . ($Installments === 1 ? ' einmalig' : '');
        } elseif ($Installments !== null && $Installments >= 2) {
            $Each = $Per !== '' ? ' (je ' . substr($Per, 3) . ')' : '';
            if ($Other === null || ($First !== null && abs($First - $Other) < 0.005)) {
                $Text = $Installments . ' Raten à ' . $this->FormatAmount($First !== null ? $First : $Other, $Currency) . $Each;
            } else {
                $Text = ($First !== null ? $this->FormatAmount($First, $Currency) . ' sofort, danach ' : '') . ($Installments - 1) . ' Raten à ' . $this->FormatAmount($Other, $Currency) . $Each;
            }
        } else {
            // Subscription (0) or unknown number of payments with recurring amounts.
            if ($Other === null || ($First !== null && abs($First - $Other) < 0.005)) {
                $Text = $this->FormatAmount($First !== null ? $First : $Other, $Currency) . $Per;
            } else {
                $Text = ($First !== null ? $this->FormatAmount($First, $Currency) . ' sofort, danach ' : '') . $this->FormatAmount($Other, $Currency) . $Per;
            }
        }
        $Test = $this->FormatDuration($Plan['test_interval']);
        if ($Test !== '' && $Text !== '') { $Text = $Test . ' testen, dann ' . $Text; }
        return $Text;
    }

    /**
     * " / Monat", " / 3 Monate", " / Jahr" for an interval like "1_month"; '' if unknown.
     */
    private function FormatPer($Interval)
    {
        $Parsed = $this->ParseInterval($Interval);
        if ($Parsed === null) { return ''; }
        list($Count, $Unit) = $Parsed;
        $Singular = array('day'=>'Tag','week'=>'Woche','month'=>'Monat','year'=>'Jahr');
        if ($Count === 1) { return ' / ' . $Singular[$Unit]; }
        return ' / ' . $this->FormatDuration($Interval);
    }

    /**
     * "7 Tage", "3 Monate", "1 Jahr" for an interval like "7_day"; '' if unknown.
     */
    private function FormatDuration($Interval)
    {
        $Parsed = $this->ParseInterval($Interval);
        if ($Parsed === null) { return ''; }
        list($Count, $Unit) = $Parsed;
        $Singular = array('day'=>'Tag','week'=>'Woche','month'=>'Monat','year'=>'Jahr');
        $Plural = array('day'=>'Tage','week'=>'Wochen','month'=>'Monate','year'=>'Jahre');
        return $Count . ' ' . ($Count === 1 ? $Singular[$Unit] : $Plural[$Unit]);
    }

    /**
     * "1_month" -> array(1, 'month'); 12 months are shown as one year. null if not parseable.
     */
    private function ParseInterval($Interval)
    {
        if (!preg_match('/^(\d+)_?(day|week|month|year)s?$/', strtolower(trim((string)$Interval)), $Match)) { return null; }
        $Count = intval($Match[1]);
        $Unit = $Match[2];
        if ($Count <= 0) { return null; }
        if ($Unit === 'month' && $Count % 12 === 0) { return array(intval($Count / 12), 'year'); }
        return array($Count, $Unit);
    }

    private function Smaller($Best, $Amount, $Currency, $Suffix)
    {
        if ($Best !== null && $Best['amount'] <= $Amount) { return $Best; }
        return array('amount'=>$Amount, 'text'=>$this->FormatAmount($Amount, $Currency) . $Suffix);
    }

    private function IsPositive($Plan, $Key)
    {
        return isset($Plan[$Key]) && is_numeric($Plan[$Key]) && (float)$Plan[$Key] > 0;
    }
}
