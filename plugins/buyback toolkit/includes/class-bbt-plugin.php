<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class BBT_Plugin {

    private static $instance = null;

    public const CPT_ITEM   = 'buyback_item';
    public const CPT_ORDER  = 'buyback_order';
    public const TAX_CAT    = 'buyback_category';
    public const NS         = 'buyback/v1';
    public const OPT_WC_PRODUCT_ID = 'bbt_wc_product_id';

    public const ST_PENDING         = 'bbt-pending';
    public const ST_UNDER_REVIEW    = 'bbt-under-review';
    public const ST_COMPLETED_PAID  = 'bbt-completed-paid';
    public const ST_PRICE_SUGGESTED = 'bbt-price-suggested';
    public const ST_RETURN          = 'bbt-return';

    /** @var BBT_Types */
    public $types;
    /** @var BBT_Cart */
    public $cart;
    /** @var BBT_Pricing */
    public $pricing;
    /** @var BBT_Woo */
    public $woo;
    /** @var BBT_Emails */
    public $emails;
    /** @var BBT_Admin */
    public $admin;
    /** @var BBT_Frontend */
    public $frontend;
    /** @var BBT_REST */
    public $rest;

    public static function instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->types    = new BBT_Types($this);
        $this->cart     = new BBT_Cart($this);
        $this->pricing  = new BBT_Pricing($this);
        $this->woo      = new BBT_Woo($this);
        $this->emails   = new BBT_Emails($this);
        $this->admin    = new BBT_Admin($this);
        $this->frontend = new BBT_Frontend($this);
        $this->rest     = new BBT_REST($this);

        // Register hooks
        $this->types->hooks();
        $this->cart->hooks();
        $this->woo->hooks();
        $this->emails->hooks();
        $this->admin->hooks();
        $this->frontend->hooks();
        $this->rest->hooks();
    }
}
