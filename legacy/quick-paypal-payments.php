<?php

// Prevent direct access.
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
/*
	Register the scripts we need
*/
use Quick_Paypal_Payments\Core\Utilities;
include 'WPHttp.class.php';
require_once plugin_dir_path( __FILE__ ) . 'functions/qpp_block.php';
function qpp_shutdown() {
    $error = error_get_last();
}

register_shutdown_function( 'qpp_shutdown' );
/*
	Add footer event to fire and include the javascript file only when needed
*/
add_action( 'wp_footer', 'qpp_display_scripts' );
add_shortcode( 'qpp', 'qpp_loop' );
add_shortcode( 'qppreport', 'qpp_report' );
add_filter(
    'plugin_action_links',
    'qpp_plugin_action_links',
    10,
    2
);
add_action( 'wp_enqueue_scripts', 'qpp_register_scripts' );
add_action( 'template_redirect', 'qpp_ipn' );
require_once __DIR__ . '/shortcode-attributes.php';
require_once __DIR__ . '/shortcode-offer.php';
require_once __DIR__ . '/numeric-setting.php';
require_once __DIR__ . '/form-name.php';
require_once __DIR__ . '/csv-cell.php';
require_once __DIR__ . '/captcha.php';
require_once __DIR__ . '/output-escaping.php';
add_action( 'wp_head', 'qpp_head_css' );
add_action( 'wp_ajax_qpp_validate_form', 'qpp_validate_form_callback' );
add_action( 'wp_ajax_nopriv_qpp_validate_form', 'qpp_validate_form_callback' );
$qpp_end_loop = false;
$qpp_current_custom = '';
$qpp_attributes = array();
require_once plugin_dir_path( __FILE__ ) . '/plan-gating.php';
require_once plugin_dir_path( __FILE__ ) . '/buttons.php';
/*
 * Paid feature code, stripped from the free build by filename. Loaded at plugin
 * load because is__premium_only() is a property of the build, not the licence,
 * so it answers correctly before Freemius has settled. Which plan may use each
 * feature is still decided by plan-gating.php and the guards at each call site
 * (QPP-90).
 */
global $quick_paypal_payments_fs;
require_once plugin_dir_path( __FILE__ ) . '/paypal-account.php';
require_once plugin_dir_path( __FILE__ ) . '/payments-admin.php';
require_once plugin_dir_path( __FILE__ ) . '/free-gold-offer.php';
require_once plugin_dir_path( __FILE__ ) . '/review-prompt.php';
require_once __DIR__ . '/ipn-log-notice.php';
require_once plugin_dir_path( __FILE__ ) . '/options.php';
/*
 * Deferred to init. This file is required while the plugin is still loading, and
 * Freemius has not finished starting up at that point, so it answers plan
 * questions differently than it does a moment later. Measured on a real install,
 * can_use_premium_code() is false at plugin load, still false at plugins_loaded,
 * and still false at init priority 0. It becomes true at init priority 1, so
 * Freemius settles on init at priority 0. Hence the priority below, which is
 * deliberately not lower.
 *
 * Asking too early meant the Stripe webhook route was never registered. Stripe
 * posted to an address that did not exist, every event came back 404, and a paid
 * order stayed pending for ever with nothing in the admin to say why. The
 * checkout worked, so the failure was invisible until somebody looked at the
 * Stripe dashboard.
 *
 * Nothing in here is needed before init. rest_api_init runs after it, and the
 * first thing that can use either file is a form submission, which is later
 * still.
 */
add_action( 'init', function () {
    global $quick_paypal_payments_fs;
}, 5 );
if ( is_admin() ) {
    require_once plugin_dir_path( __FILE__ ) . '/settings.php';
}
/*
	Function which displays registered scripts
	ONLY IF $qpp_shortcode_exists EXISTS
*/
function qpp_display_scripts() {
    global $qpp_shortcode_exists;
    if ( $qpp_shortcode_exists ) {
        wp_print_scripts( 'qpp_script' );
    }
}

function qpp_register_scripts() {
    global $quick_paypal_payments_fs;
    $qpp_setup = qpp_get_stored_setup();
    $qpp_deps = array('jquery', 'wp-api-fetch');
    wp_register_script(
        'paypal_checkout_js',
        "https://www.paypalobjects.com/api/checkout.js",
        array('qpp_script'),
        null,
        true
    );
    wp_register_script(
        'qpp_script',
        plugins_url( 'payments.js', __FILE__ ),
        $qpp_deps,
        qpp_asset_version( __DIR__ . '/payments.js' ),
        true
    );
    wp_localize_script( 'qpp_script', 'qpp_data', array(
        'ajax_url' => admin_url( 'admin-ajax.php' ),
    ) );
    wp_register_style(
        'qpp_style',
        plugins_url( 'payments.css', __FILE__ ),
        array(),
        qpp_asset_version( __DIR__ . '/payments.css' )
    );
    /*
     * The generated form styles used to be written to custom.css inside the plugin
     * folder. Plugin folders are wiped on upgrade, so that file was lost on every
     * update, and writing to it is not allowed. The styles are now always printed
     * inline by qpp_head_css(), which is the path the 'head' setting already used.
     */
    add_action( 'wp_head', 'qpp_head_css' );
    wp_register_style(
        'jquery-style',
        plugins_url( 'jquery-ui.css', __FILE__ ),
        array(),
        '1.8.9'
    );
}

/*
	@Change
	@Add function qpp_validate_form
*/
function qpp_validate_form_callback(  $degrade = false  ) {
    global $quick_paypal_payments_fs;
    if ( !wp_doing_ajax() ) {
        return;
    }
    if ( !isset( $_POST['qpp_payment_nonce'] ) || !wp_verify_nonce( $_POST['qpp_payment_nonce'], 'qpp_payment_form' ) ) {
        wp_send_json_error( array(
            'message' => 'Invalid nonce',
        ) );
        wp_die();
    }
    /*
     * The shortcode attributes set the price, so only signed ones are used.
     * See shortcode-attributes.php.
     */
    $sc = qpp_verified_shortcode_attributes( ( isset( $_POST['qpp_sc'] ) ? sanitize_text_field( wp_unslash( $_POST['qpp_sc'] ) ) : '' ) );
    $combine = false;
    $itemamount = ( isset( $_REQUEST['itemamount'] ) ? sanitize_text_field( $_REQUEST['itemamount'] ) : 0 );
    $setup = qpp_get_stored_setup();
    $json = new stdClass();
    if ( isset( $_POST['form_id'] ) ) {
        $formerrors = array();
        $form = qpp_sanitize_form_name( sanitize_text_field( wp_unslash( $_POST['form_id'] ) ) );
        $style = qpp_get_stored_style( $form );
        $error = qpp_get_stored_error( $form );
        $currency = qpp_get_stored_curr();
        $currency = qpp_ensure_currency( $currency, $form );
        $current_currency = $currency[$form];
        $qpp = qpp_get_stored_options( $form );
        $send = qpp_get_stored_send( $form );
        $json = (object) array(
            'success'     => false,
            'errors'      => array(),
            'display'     => $error['errortitle'],
            'blurb'       => $error['errorblurb'],
            'error_color' => $style['error-colour'],
        );
        /*
         * Tampered attributes get the form's ordinary error message and nothing
         * else: no order is recorded and no payment form is built. The posted
         * form_id must also be the signed form, or the submission would be
         * validated against one form's settings and priced with another's.
         */
        if ( false === $sc || qpp_get_element( $sc, 'form' ) !== $form || !qpp_shortcode_attributes_are_offered( $sc ) ) {
            $json->errors[] = (object) array(
                'name'  => 'form',
                'error' => 'error',
            );
            echo json_encode( $json );
            wp_die();
        }
        $info = qpp_default_merge_v( wp_unslash( $_POST ) );
        /*
         * Always validate. Applying a coupon is an ordinary page post, never this
         * ajax call, so a qppapply field here was only ever a way to skip
         * validation and reach payment with an unchecked price.
         */
        if ( !qpp_verify_form(
            $info,
            $formerrors,
            $form,
            $sc
        ) ) {
            $json->success = false;
            /* Format Form Errors */
            foreach ( $formerrors as $k => $v ) {
                if ( $k == 'captcha' ) {
                    $k = 'maths';
                }
                if ( $k == 'use_stock' ) {
                    $k = 'stock';
                }
                if ( $k == 'use_cf' ) {
                    $k = 'cf';
                }
                if ( $k == 'useterms' ) {
                    $k = 'termschecked';
                }
                if ( $k == 'use_message' ) {
                    $k = 'yourmessage';
                }
                $json->errors[] = (object) array(
                    'name'  => $k,
                    'error' => $v,
                );
            }
        } else {
            $json->success = true;
            // No errors
            $v = array();
            $form = $amount = $id = '';
            $v = qpp_formulate_v(
                $sc,
                $form,
                $amount,
                $id
            );
            if ( strlen( $amount ) ) {
                $v['amount'] = $amount;
            }
            if ( strlen( $id ) ) {
                $v['reference'] = $id;
            }
            $payment = qpp_process_values(
                $v,
                $form,
                $combine,
                $itemamount
            );
            /*
             * PayPal cannot take nothing, and an order expecting nothing could
             * be settled by paying nothing, so a coupon worth the whole order is
             * refused, with a message saying why.
             */
            if ( !(qpp_payment_amount_due( $payment ) > 0) ) {
                $json->success = false;
                $json->blurb = esc_html__( 'This coupon covers the whole amount, so there is nothing to pay. Please contact us.', 'quick-paypal-payments' );
                $json->errors[] = (object) array(
                    'name'  => 'couponblurb',
                    'error' => 'error',
                );
                echo json_encode( $json );
                wp_die();
            }
            $json->html = qpp_process_form(
                $v,
                $form,
                $payment,
                $combine,
                $itemamount
            );
            /*
             * A Stripe payment has no form to post. The response carries the
             * address of the checkout page instead and the script follows it.
             * Without this the browser looked for a form that was not there and
             * the customer sat on a spinner.
             */
            global $qpp_stripe_redirect;
            if ( !empty( $qpp_stripe_redirect ) ) {
                $json->redirect = $qpp_stripe_redirect;
            }
        }
    } else {
        // error
    }
    echo json_encode( $json );
    wp_die();
}

function qpp_default_merge_v(  $array  ) {
    $defaults = array(
        'quantity'      => false,
        'itemvalue'     => false,
        'stock'         => false,
        'cf'            => false,
        'otheramount'   => false,
        'couponblurb'   => false,
        'yourmessage'   => false,
        'datepicker'    => false,
        'qtyproduct'    => false,
        'combine'       => false,
        'couponapplied' => false,
        'couponget'     => false,
        'maths'         => false,
        'explodepay'    => false,
        'explode'       => false,
        'recurring'     => false,
        'termschecked'  => false,
        'consent'       => false,
        'email'         => false,
        'setref'        => false,
        'reference'     => false,
        'setpay'        => false,
        'amount'        => false,
        'fixedamount'   => false,
        'couponerror'   => false,
        'noproduct'     => false,
        'items'         => array(),
        'thesum'        => false,
        'answer'        => false,
        'firstname'     => false,
        'lastname'      => false,
        'address1'      => false,
        'address2'      => false,
        'city'          => false,
        'state'         => false,
        'zip'           => false,
        'country'       => false,
        'night_phone_b' => false,
    );
    // Apply values to the default array
    foreach ( $array as $k => $v ) {
        $defaults[$k] = $v;
    }
    return $defaults;
}

function qpp_reference_type(  $qpp  ) {
    global $quick_paypal_payments_fs;
    $qpp_fixedref = false;
    if ( !$qpp_fixedref ) {
        return 'input';
    }
}

/**
 * Guarantees the currency array has an entry for this form.
 *
 * qpp_get_stored_curr() only defaults the blank key, the one belonging to the
 * default form, so every named form whose currency has never been saved was read
 * as a missing array key. That raised a PHP warning on the front end of any page
 * carrying such a form, above the form itself, which is where a customer is
 * about to type their card details.
 *
 * Falls back to the default form's currency, then to USD, which is what
 * qpp_get_default_curr() has always used.
 *
 * @param array  $currency Currency keyed by form.
 * @param string $form     Form id.
 *
 * @return array
 */
function qpp_ensure_currency(  $currency, $form  ) {
    if ( !is_array( $currency ) ) {
        $currency = array();
    }
    if ( isset( $currency[$form] ) && '' !== $currency[$form] ) {
        return $currency;
    }
    $currency[$form] = ( isset( $currency[''] ) && '' !== $currency[''] ? $currency[''] : 'USD' );
    return $currency;
}

function qpp_collect_data(  $form  ) {
    global $quick_paypal_payments_fs;
    $qpp = qpp_get_stored_options( $form );
    $coupon = qpp_get_stored_coupon( $form );
    $currency = qpp_get_stored_curr();
    $currency = qpp_ensure_currency( $currency, $form );
    /*
     * Only read the request body when this is a genuine submission of one of our
     * own forms. A normal page render carries no POST data, so the only request
     * this changes is a forged cross-site post, which is now ignored rather than
     * used to repopulate the form.
     */
    $d = array();
    if ( isset( $_POST['qpp_payment_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['qpp_payment_nonce'] ) ), 'qpp_payment_form' ) ) {
        $d = qpp_sanitize( wp_unslash( $_POST ) );
    }
    global $qpp_attributes;
    $atts = $qpp_attributes[$form];
    /*
    	Lets check what kinda reference we have
    */
    $isCombined = false;
    $returning = [
        'reference' => [],
        'amount'    => [],
        'stock'     => -1,
        'labels'    => '',
        'other'     => [
            'use' => qpp_get_element( $qpp, 'combobox' ) == 'checked',
        ],
    ];
    /*
    	Do attributes
    */
    if ( isset( $atts['id'] ) ) {
        $qpp['inputreference'] = $atts['id'];
    }
    if ( isset( $atts['amount'] ) && !empty( $atts['amount'] ) ) {
        $qpp['fixedamount'] = 'checked';
        $qpp['inputamount'] = $atts['amount'];
    }
    if ( isset( $atts['stock'] ) ) {
        $returning['stock'] = $atts['stock'];
    }
    switch ( qpp_reference_type( $qpp ) ) {
        case 'choice':
            $qpp_combine = false;
            if ( !$qpp_combine ) {
                $temp = explode( ',', $qpp['inputreference'] );
                foreach ( $temp as $v ) {
                    $options[] = [
                        'name' => trim( $v ),
                    ];
                }
            }
            $returning['reference']['options'] = $options;
            if ( isset( $d['reference'] ) ) {
                $returning['reference']['value'] = $d['reference'];
            } else {
                $returning['reference']['value'] = trim( implode( '&', $options[0] ) );
            }
            $returning['reference']['type'] = 'choice';
            break;
        case 'text':
            // static text
            $returning['reference']['options'] = [];
            $returning['reference']['value'] = $qpp['inputreference'];
            $returning['reference']['type'] = 'text';
            $returning['reference']['default'] = $qpp['inputreference'];
            break;
        case 'input':
            $returning['reference']['options'] = [];
            if ( isset( $d['reference'] ) ) {
                $returning['reference']['value'] = $d['reference'];
            } else {
                $returning['reference']['value'] = '';
            }
            $returning['reference']['type'] = 'input';
            $returning['reference']['default'] = $qpp['inputreference'];
            break;
    }
    $returning['combined'] = $isCombined;
    /*
    	Now calculate amount
    */
    if ( $isCombined ) {
        $explode = explode( '&', $returning['reference']['value'] );
        $returning['amount']['values'] = [];
        foreach ( $returning['reference']['options'] as $v ) {
            $returning['amount']['values'][] = (float) $v['value'];
        }
        $returning['amount']['value'] = (float) $explode[1];
        $returning['amount']['type'] = 'combined';
        // disallow the other box for combined values
        $returning['other']['use'] = false;
    } else {
        if ( $qpp['fixedamount'] == 'checked' ) {
            // Fixed Amount, involves flat fee, dropdown, radio
            $list = explode( ',', $qpp['inputamount'] );
            $qpp_pricelist = false;
            if ( !$qpp_pricelist ) {
                /*
                 * Just a fixed value. Where no price list is offered, a list from
                 * the shortcode charges its first price, the rule the stored
                 * setting follows, rather than being read as one large number.
                 */
                $returning['amount']['values'] = [];
                $returning['amount']['type'] = 'fixed';
                $returning['amount']['value'] = (float) qpp_format_amount( $currency[$form], $qpp, trim( $list[0] ) );
            }
        } else {
            // Input amount
            if ( isset( $d['amount'] ) ) {
                if ( $d['amount'] == $qpp['inputamount'] ) {
                    $returning['amount']['value'] = 0;
                } else {
                    $returning['amount']['value'] = (float) qpp_format_amount( $currency[$form], $qpp, $d['amount'] );
                }
            } else {
                $returning['amount']['value'] = 0;
            }
            $returning['amount']['values'] = [];
            $returning['amount']['type'] = 'input';
        }
    }
    $returning['currency'] = qpp_currency( $form );
    /*
    	Factor In Attributes
    */
    return $returning;
}

/**
 * Every field key a payment form submission can carry.
 *
 * Shared between seeding the defaults and copying the posted values, so the two
 * cannot drift apart and leave a key that is read but never defined.
 *
 * @return string[]
 */
function qpp_submitted_field_keys() {
    return array(
        'reference',
        'amount',
        'stock',
        'quantity',
        'option1',
        'couponblurb',
        'maths',
        'thesum',
        'answer',
        'termschecked',
        'yourmessage',
        'datepicker',
        'email',
        'firstname',
        'lastname',
        'address1',
        'address2',
        'city',
        'state',
        'zip',
        'country',
        'night_phone_b',
        'combine',
        'srt',
        'cf',
        'consent'
    );
}

function qpp_formulate_v(
    $atts,
    &$form = '',
    &$amount = '',
    &$id = '',
    &$stock = '',
    &$labels = ''
) {
    global $quick_paypal_payments_fs;
    extract( shortcode_atts( array(
        'form'   => '',
        'amount' => '',
        'id'     => '',
        'stock'  => '',
        'labels' => '',
    ), $atts ) );
    $form = qpp_sanitize_form_name( $form );
    $qpp = qpp_get_stored_options( $form );
    $address = qpp_get_stored_address( $form );
    $coupon = qpp_get_stored_coupon( $form );
    $currency = qpp_get_stored_curr();
    $currency = qpp_ensure_currency( $currency, $form );
    $shortcodereference = '';
    // Will be used at the end
    $total = 0;
    global $qpp_attributes;
    $qpp_attributes[$form] = $atts;
    /*
    	Make sure this form is the form which is being submitted
    */
    if ( isset( $_REQUEST['form_id'] ) && $_REQUEST['form_id'] == $form ) {
        /*
         * A payment link and a submitted form both arrive here. Only a value
         * from the link is a prefill; what a buyer submits keeps its handling,
         * so a choice such as "T-shirt [L]" reaches the order as chosen.
         */
        if ( isset( $_REQUEST["reference"] ) ) {
            $id = ( isset( $_POST["reference"] ) ? sanitize_text_field( wp_unslash( $_POST["reference"] ) ) : qpp_clean_prefill( wp_unslash( $_GET["reference"] ?? '' ) ) );
        }
        if ( isset( $_REQUEST["amount"] ) ) {
            $amount = ( isset( $_POST["amount"] ) ? sanitize_text_field( wp_unslash( $_POST["amount"] ) ) : qpp_clean_prefill( wp_unslash( $_GET["amount"] ?? '' ) ) );
        }
        if ( isset( $_REQUEST["item"] ) ) {
            $qpp['stocklabel'] = ( isset( $_POST["item"] ) ? sanitize_text_field( wp_unslash( $_POST["item"] ) ) : qpp_clean_prefill( wp_unslash( $_GET["item"] ?? '' ) ) );
        }
        /*
         * A posted 'form' used to switch which form's settings applied, letting
         * a buyer price a submission with a cheaper form. The form comes from
         * the shortcode only.
         */
    }
    $arr = array(
        'email',
        'firstname',
        'lastname',
        'address1',
        'address2',
        'city',
        'state',
        'zip',
        'country',
        'night_phone_b'
    );
    foreach ( $arr as $item ) {
        $v[$item] = $address[$item];
    }
    $v['form_data'] = qpp_collect_data( $form );
    $v['quantity'] = 1;
    $v['itemvalue'] = $v['mailchimp'] = $v['couponerror'] = $v['option1'] = $v['noproduct'] = false;
    $v['stock'] = $qpp['stocklabel'];
    $v['cf'] = $qpp['cflabel'];
    $v['otheramount'] = $qpp['comboboxlabel'];
    $v['couponblurb'] = '';
    $v['yourmessage'] = $qpp['messagelabel'];
    $v['datepicker'] = '';
    $v['coupon'] = false;
    for ($i = 1; $i <= 9; $i++) {
        $v['qtyproduct' . $i] = '0';
    }
    $v['srt'] = $qpp['recurringhowmany'];
    /*
     * Seed every key a submission can carry, so a field that was not posted is
     * empty rather than undefined. An unticked checkbox is not posted at all, so
     * without this the terms and consent checks warn on exactly the submission
     * they exist to catch. Only keys with no default already set are touched.
     */
    foreach ( qpp_submitted_field_keys() as $item ) {
        if ( !isset( $v[$item] ) ) {
            $v[$item] = '';
        }
    }
    /*
     * Only read the request body when this is a genuine submission of one of our
     * own forms. A normal page render carries no POST data, so the only request
     * this changes is a forged cross-site post, which is now ignored rather than
     * used to repopulate the form.
     */
    $d = array();
    if ( isset( $_POST['qpp_payment_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['qpp_payment_nonce'] ) ), 'qpp_payment_form' ) ) {
        $d = qpp_sanitize( wp_unslash( $_POST ) );
    }
    for ($i = 1; $i <= 9; $i++) {
        if ( isset( $d['qtyproduct' . $i] ) ) {
            $v['qtyproduct' . $i] = $d['qtyproduct' . $i];
        }
    }
    if ( isset( $d['qppapply' . $form] ) || isset( $d['qppsubmit' . $form] ) || isset( $d['qppsubmit' . $form . '_x'] ) ) {
        // check for combobox option
        if ( isset( $d['otheramount'] ) && isset( $d['use_other_amount'] ) ) {
            if ( strtolower( $d['use_other_amount'] ) == 'true' ) {
                /* $d['amount'] = $d['otheramount']; */
            }
        }
        if ( $qpp['use_options'] && $qpp['optionselector'] == 'optionscheckbox' ) {
            $checks = '';
            $arr = explode( ",", $qpp['optionvalues'] );
            foreach ( $arr as $key ) {
                if ( $d['option1_' . str_replace( ' ', '', $key )] ) {
                    $checks .= $key . ', ';
                }
            }
            $d['option1'] = rtrim( $checks, ', ' );
        }
        foreach ( qpp_submitted_field_keys() as $item ) {
            if ( isset( $d[$item] ) ) {
                $v[$item] = $d[$item];
            }
        }
        $v['srt'] = qpp_get_element( $qpp, 'recurringhowmany', '' );
        /*
         * A form with no quantity field sells one. A posted quantity used to be
         * taken anyway, and zero priced the item at nothing, leaving only
         * postage in the order total and its expectation.
         */
        if ( !qpp_get_element( $qpp, 'use_quantity' ) ) {
            $v['quantity'] = 1;
        }
    }
    $v['items'] = array();
    $qpp_multiples = false;
    if ( !$qpp_multiples ) {
        // Check for the otheramount case
        $using = $v['form_data']['amount']['value'];
        if ( $v['form_data']['other']['use'] ) {
            if ( $v['form_data']['other']['toggled'] ) {
                $using = $v['form_data']['other']['value'];
            }
        }
        $v['items'][] = array(
            'item_name' => (string) qpp_get_element( $v, 'reference' ),
            'amount'    => ( isset( $currency[$form] ) ? (float) qpp_format_amount( $currency[$form], $qpp, $using ) : 0 ),
            'quantity'  => (int) $v['quantity'],
        );
        $total = $v['items'][0]['amount'] * $v['items'][0]['quantity'];
    }
    $discount = 0;
    if ( $v['coupon'] ) {
        $discount = $v['coupon']['value'];
        if ( $v['coupon']['type'] == 'percent' ) {
            $discount = $total * ($discount * 0.01);
        }
    }
    $v['aftercoupon'] = $total - $discount;
    $v['amount'] = $total;
    $amount = $v['amount'];
    /*
    	Fix email
    */
    if ( $qpp['useemail'] && !$qpp['useaddress'] ) {
        if ( $v['email'] == $address['email'] ) {
            $v['email'] = $qpp['emailblurb'];
        }
    }
    return $v;
}

function qpp_get_total(  $a  ) {
    $total = 0;
    foreach ( $a as $item ) {
        $total += $item['amount'] * $item['quantity'];
    }
    return $total;
}

function qpp_loop(  $atts, $from_admin_settings = false  ) {
    global $quick_paypal_payments_fs;
    $qpp_setup = qpp_get_stored_setup();
    if ( !wp_script_is( 'qpp_script', 'registered' ) ) {
        qpp_register_scripts();
    }
    wp_enqueue_script( 'paypal_checkout_js' );
    wp_enqueue_script( 'qpp_script' );
    wp_enqueue_style( 'qpp_style' );
    // Form styles are printed inline by qpp_head_css(), see qpp_register_scripts().
    add_action( 'wp_head', 'qpp_head_css' );
    wp_enqueue_script( "jquery-effects-core" );
    // Uses the copy of jquery-ui.css bundled with the plugin; assets must not be loaded from a remote host.
    wp_enqueue_style( 'jquery-style' );
    /*
    	Let the rest of wordpress know that there is a shortcode that we're looking for!
    */
    global $qpp_shortcode_exists, $qpp_end_loop;
    if ( $qpp_end_loop ) {
        return;
    }
    $qpp_shortcode_exists = true;
    /*
     * The form name reaches option names, attributes and an inline script, and
     * a Contributor writes it. Cleaned once here so the form rendered, the
     * attributes signed and the form_id posted back all agree (QPP-60).
     */
    if ( !is_array( $atts ) ) {
        $atts = array();
    }
    if ( isset( $atts['form'] ) ) {
        $atts['form'] = qpp_sanitize_form_name( $atts['form'] );
    }
    /*
     * A ?form= link picks which of the merchant's forms a plain [qpp] shows.
     * A shortcode carrying any other attribute keeps its own form, so a price
     * written for one form is never applied to another.
     * Read only, from a link shared with customers, so no nonce applies; see
     * the prefill note in qpp_display_form(). Applied here, before anything is
     * read for the form, so the settings, the signed attributes and the posted
     * form_id all name the same form.
     */
    $qpp_other_atts = array_diff_key( array_filter( $atts, static function ( $value ) {
        return '' !== (string) $value;
    } ), array(
        'form' => true,
    ) );
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only choice of a configured form from a shareable link; no state change.
    if ( empty( $atts['form'] ) && array() === $qpp_other_atts && isset( $_GET['form'] ) ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
        $atts['form'] = qpp_prefill_form_name( $qpp_setup, sanitize_text_field( wp_unslash( $_GET['form'] ) ) );
    }
    $form = $amount = $id = '';
    $v = qpp_formulate_v(
        $atts,
        $form,
        $amount,
        $id
    );
    $form = ( $form ? $form : 'default' );
    ob_start();
    $v = array();
    $form = $amount = $id = '';
    $v = qpp_formulate_v(
        $atts,
        $form,
        $amount,
        $id
    );
    if ( isset( $_POST['qppsubmit' . $form] ) || isset( $_POST['qppsubmit' . $form . '_x'] ) ) {
        if ( !wp_verify_nonce( $_REQUEST['qpp_payment_nonce'], 'qpp_payment_form' ) ) {
            die( 'Security check' );
        }
        if ( $from_admin_settings ) {
            check_admin_referer( 'qpp_admin_form_nonce', 'qpp_admin_form_nonce' );
        }
        /*
         * The shortcode being rendered is right here, so validate against its
         * own attributes. The posted copy is the buyer's to change.
         */
        $sc = ( is_array( $atts ) ? $atts : array() );
        $combine = false;
        $itemamount = ( isset( $_REQUEST['itemamount'] ) ? sanitize_text_field( $_REQUEST['itemamount'] ) : 0 );
        $formerrors = array();
        /*
         * Always validate. A coupon being applied on its own posts qppapply
         * without qppsubmit and never reaches this branch; posting both was only
         * a way to skip validation and reach payment with an unchecked price.
         */
        if ( !qpp_verify_form(
            $v,
            $formerrors,
            $form,
            $sc
        ) ) {
            qpp_display_form(
                $v,
                $formerrors,
                $form,
                $atts,
                $from_admin_settings
            );
        } else {
            if ( $amount ) {
                $v['amount'] = $amount;
            }
            if ( $id ) {
                $v['reference'] = $id;
            }
            $payment = qpp_process_values(
                $v,
                $form,
                $combine,
                $itemamount
            );
            // As the ajax submission: a coupon with a use limit is held for this
            // order, or refused (QPP-89).
            $qpp_coupon_refusal = '';
            // As the ajax submission: nothing due is never handed to PayPal.
            if ( !(qpp_payment_amount_due( $payment ) > 0) ) {
                $v['nothingdue'] = esc_html__( 'This coupon covers the whole amount, so there is nothing to pay. Please contact us.', 'quick-paypal-payments' );
                $formerrors['couponblurb'] = 'error';
                qpp_display_form(
                    $v,
                    $formerrors,
                    $form,
                    $atts,
                    $from_admin_settings
                );
            } elseif ( '' !== $qpp_coupon_refusal ) {
                $v['nothingdue'] = esc_html( $qpp_coupon_refusal );
                $v['couponerror'] = $qpp_coupon_refusal;
                $v['couponapplied'] = '';
                $v['coupon'] = false;
                $formerrors['couponblurb'] = 'error';
                qpp_display_form(
                    $v,
                    $formerrors,
                    $form,
                    $atts,
                    $from_admin_settings
                );
            } else {
                echo wp_kses( qpp_process_form(
                    $v,
                    $form,
                    $payment,
                    $combine,
                    $itemamount
                ), qpp_allowed_html() );
                global $qpp_stripe_redirect;
                if ( !empty( $qpp_stripe_redirect ) ) {
                    // Printed rather than enqueued: wp_kses() strips a script tag out of
                    // the markup above, and the footer may already have gone out.
                    wp_print_inline_script_tag( 'window.location.href = ' . wp_json_encode( $qpp_stripe_redirect ) . ';' );
                } else {
                    wp_add_inline_script( 'qpp_script', 'document.getElementById("frmCart").submit()', 'after' );
                }
            }
        }
    } else {
        $digit1 = wp_rand( 1, 10 );
        $digit2 = wp_rand( 1, 10 );
        if ( $digit2 >= $digit1 ) {
            $v['thesum'] = "{$digit1} + {$digit2}";
            $v['answer'] = qpp_captcha_token( $digit1 + $digit2 );
        } else {
            $v['thesum'] = "{$digit1} - {$digit2}";
            $v['answer'] = qpp_captcha_token( $digit1 - $digit2 );
        }
        qpp_display_form(
            $v,
            array(),
            $form,
            $atts,
            $from_admin_settings
        );
    }
    $output_string = ob_get_contents();
    ob_end_clean();
    // Square brackets are written as character references (output-escaping.php).
    return qpp_inert_shortcodes( $output_string );
}

function qpp_display_form(
    $values,
    $errors,
    $id,
    $attr = '',
    $from_admin_settings = false
) {
    /** @var \Freemius $quick_paypal_payments_fs Freemius global object. */
    global $quick_paypal_payments_fs;
    if ( !$attr ) {
        $attr = array();
    }
    $id = qpp_sanitize_form_name( $id );
    /*
     * Every error key this function reads, defaulted to no error.
     *
     * The form is rendered with an empty $errors array on a first view, and the
     * field blocks read $errors['x'] directly, so each field that is switched on
     * raised a PHP warning on every render. Only three showed at once because
     * the rest sit behind features that were off. Defaulting here fixes all of
     * them, rather than guarding twenty six read sites one at a time.
     *
     * use_constent is a misspelling of use_consent that has been read here for
     * years while nothing ever writes it, so that error could never have
     * displayed. Listed so it stays harmless; fixing the spelling is a
     * behaviour change and belongs on its own.
     */
    $errors = array_merge( array(
        'captcha'        => '',
        'email'          => '',
        'quantity'       => '',
        'srt'            => '',
        'use_cf'         => '',
        'use_constent'   => '',
        'use_message'    => '',
        'use_stock'      => '',
        'useterms'       => '',
        'yourdatepicker' => '',
    ), ( is_array( $errors ) ? $errors : array() ) );
    $qpp = qpp_get_stored_options( $id );
    /*
     * Prefill the payment form from the query string, so a merchant can link a
     * customer straight to a form with the payment reference or coupon already
     * filled in. This is a documented feature, not a submission path: it only
     * seeds the values rendered back into the form, and nothing is stored or
     * paid until the form is submitted and its nonce verified.
     *
     * A nonce is deliberately not applicable. These links are shared with
     * customers, so they cannot carry a per-user nonce, and there is nothing to
     * protect against - no state changes here. Values are sanitised on the way
     * in and escaped on the way out.
     */
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only prefill of a public form from a shareable link; no state change.
    $prefill = wp_unslash( $_GET );
    /*
     * ?form= is resolved in qpp_loop(), before anything is read for the form.
     * Applying it here as well came too late: the default form's settings had
     * already been read and its attributes signed (QPP-60).
     */
    if ( isset( $prefill['reference'] ) ) {
        $values['reference'] = qpp_clean_prefill( $prefill['reference'] );
        $values['setref'] = true;
    }
    $qpp_form = qpp_get_stored_setup();
    $error = qpp_get_stored_error( $id );
    $coupon = qpp_get_stored_coupon( $id );
    $send = qpp_get_stored_send( $id );
    $style = qpp_get_stored_style( $id );
    $currency = qpp_get_stored_curr();
    $currency = qpp_ensure_currency( $currency, $id );
    $address = qpp_get_stored_address( $id );
    $messages = qpp_get_stored_messages();
    $list = qpp_get_stored_mailinglist();
    $curr = ( !isset( $currency[$id] ) || $currency[$id] == '' ? 'USD' : $currency[$id] );
    $check = preg_replace( '/[^.0-9]/', '', $values['amount'] );
    $decimal = array(
        'HKD',
        'JPY',
        'MYR',
        'TWD'
    );
    $d = '2';
    foreach ( $decimal as $item ) {
        if ( isset( $currency[$id] ) && $item == $currency[$id] ) {
            $d = '0';
        }
    }
    $p = $h = '';
    $c = qpp_currency( $id );
    $t = ( $id ? $id : 'default' );
    $hd = $style['header-type'];
    $content = '';
    if ( $id ) {
        $formstyle = $id;
    } else {
        $formstyle = 'default';
    }
    if ( !empty( $qpp['title'] ) ) {
        $qpp['title'] = '<' . $hd . ' id="qpp_reload" class="qpp-header">' . $qpp['title'] . '</' . $hd . '>';
    }
    if ( !empty( $qpp['blurb'] ) ) {
        $qpp['blurb'] = '<p class="qpp-blurb">' . $qpp['blurb'] . '</p>';
    }
    $content .= '<div class="qpp-style ' . esc_attr( $formstyle ) . '"><div id="' . $style['border'] . '">';
    $content .= '<form id="' . esc_attr( 'frmPayment' . $t ) . '" name="' . esc_attr( 'frmPayment' . $t ) . '" method="post" action="">';
    /*
     * array_filter, not count. Every error key is defaulted to an empty string at
     * the top of this function, so the array always has keys and counting them
     * would always be true. That would take the error branch on a first view and
     * the form would lose its heading and blurb, which is exactly what happened
     * when the defaults were added. This asks the question that was always meant:
     * are any of them set.
     */
    if ( count( array_filter( $errors ) ) > 0 || $values['noproduct'] ) {
        wp_add_inline_script( 'qpp_script', 'document.querySelector("#qpp_reload").scrollIntoView()' );
        $content .= "<" . $hd . " class='qpp-header' id='qpp_reload' style='color:" . $style['error-colour'] . ";'>" . $error['errortitle'] . "</" . $hd . ">\n        <p class='qpp-blurb' style='color:" . $style['error-colour'] . ";'>" . (( qpp_get_element( $values, 'nothingdue' ) ? $values['nothingdue'] : $error['errorblurb'] )) . "</p>";
        $arr = array(
            'amount',
            'reference',
            'quantity',
            'use_stock',
            'use_cf',
            'answer',
            'quantity',
            'email',
            'firstname',
            'lastname',
            'address1',
            'address2',
            'city',
            'state',
            'zip',
            'country',
            'night_phone_b'
        );
        foreach ( $arr as $item ) {
            if ( isset( $errors[$item] ) ) {
                if ( $errors[$item] == 'error' ) {
                    $errors[$item] = ' style="border:1px solid ' . $style['error-colour'] . ';" ';
                }
            }
        }
        if ( isset( $errors['useterms'] ) ) {
            if ( $errors['useterms'] ) {
                $errors['useterms'] = 'border:1px solid ' . $style['error-colour'] . ';';
            }
        }
        if ( isset( $errors['captcha'] ) ) {
            if ( $errors['captcha'] ) {
                $errors['captcha'] = 'border:1px solid ' . $style['error-colour'] . ';';
            }
        }
        if ( isset( $errors['quantity'] ) ) {
            if ( $errors['quantity'] ) {
                $errors['quantity'] = 'border:1px solid ' . $style['error-colour'] . ';';
            }
        }
    } else {
        $content .= $qpp['title'];
        if ( isset( $qpp['paypal-url'] ) ) {
            if ( $qpp['paypal-url'] && $qpp['paypal-location'] == 'imageabove' ) {
                $content .= '<img src="' . esc_url( $qpp['paypal-url'] ) . '" alt="" />';
            }
        }
        $content .= $qpp['blurb'];
    }
    /*
    	Build shortcode value array
    */
    $attr['post'] = get_the_ID();
    $content .= '<input type="hidden" name="qpp_sc" value="' . esc_attr( qpp_sign_shortcode_attributes( $attr ) ) . '" />';
    $content .= '<input type="hidden" name="form_id" value="' . esc_attr( $id ) . '" />';
    $content .= '<input type="hidden" name="currencybefore" value="' . esc_attr( $c['b'] ) . '" />';
    $content .= '<input type="hidden" name="currencyafter" value="' . esc_attr( $c['a'] ) . '" />';
    $content .= wp_nonce_field(
        'qpp_payment_form',
        'qpp_payment_nonce',
        true,
        false
    );
    /*
    	Labels
    */
    switch ( $style['labeltype'] ) {
        case 'tiny':
            $label = 1;
            break;
        case 'hiding':
            $label = 2;
            break;
        case 'plain':
            $label = 3;
            break;
    }
    $data = $values['form_data'];
    $qpp_multiples = false;
    foreach ( explode( ',', $qpp['sort'] ) as $name ) {
        switch ( $name ) {
            case 'field1':
                if ( !$qpp['use_multiples'] ) {
                    switch ( $data['reference']['type'] ) {
                        case 'choice':
                            $content .= '<p class="input" >' . $qpp['shortcodereference'] . '</p>';
                            $content .= qpp_reference_choice( $qpp['refselector'], $data );
                            break;
                        case 'text':
                            $content .= '<p class="input" >' . $qpp['shortcodereference'] . ' ' . qpp_esc_visitor_html( $data['reference']['value'] ) . '</p><input type="hidden" name="reference" value="' . esc_attr( $data['reference']['value'] ) . '" />';
                            break;
                        case 'input':
                            $required = ( !qpp_get_element( $errors, 'reference', false ) ? ' class="required" ' : '' );
                            $content .= qpp_nice_label(
                                'reference' . $id,
                                'reference',
                                'text',
                                $qpp['inputreference'],
                                $label,
                                $required . qpp_get_element( $errors, 'reference', false ),
                                ( $data['reference']['value'] ? $data['reference']['value'] : $qpp['inputreference'] )
                            );
                            break;
                    }
                }
                break;
            case 'field2':
                if ( $qpp['use_stock'] ) {
                    $requiredstock = ( !qpp_get_element( $errors, 'use_stock' ) && $qpp['ruse_stock'] ? ' class="required" ' : '' );
                    if ( $qpp['fixedstock'] || isset( $_REQUEST["item"] ) ) {
                        /*
                         * A fixed item number is printed rather than offered as a field. With
                         * no item set, $values['stock'] is still the placeholder from the
                         * settings screen, so the form printed the words "Item Number" where
                         * the item number should be. Nothing to show means show nothing.
                         */
                        if ( '' !== trim( (string) $values['stock'] ) && $values['stock'] !== $qpp['stocklabel'] ) {
                            // The item number can come from the link, so it is the visitor's text.
                            $content .= '<p class="input" >' . qpp_esc_visitor_html( $values['stock'] ) . '</p>';
                        }
                    } else {
                        $content .= qpp_nice_label(
                            'stock' . $id,
                            'stock',
                            'text',
                            $qpp['stocklabel'],
                            $label,
                            $requiredstock . $errors['use_stock'],
                            $values['stock']
                        );
                    }
                }
                break;
            case 'field3':
                if ( $qpp['use_quantity'] && !$qpp['use_multiples'] ) {
                    $content .= '<p>
                <span class="input">' . $qpp['quantitylabel'] . '</span>
                <input type="text" style=" ' . qpp_get_element( $errors, 'quantity' ) . 'width:3em;margin-left:5px" id="qppquantity' . $t . '"  name="quantity"  placeholder="' . esc_attr( $values['quantity'] ) . '" value="' . esc_attr( $values['quantity'] ) . '"/>';
                    if ( $qpp['quantitymax'] ) {
                        $content .= '&nbsp;' . $qpp['quantitymaxblurb'];
                    }
                    $content .= '</p>';
                } else {
                    $content .= '<input type="hidden" id="qppquantity' . $t . '" name="quantity" value="1">';
                }
                break;
            case 'field4':
                if ( !$qpp['use_multiples'] ) {
                    $qpp_slider = false;
                    if ( !$qpp_slider ) {
                        $qpp_pricelist = false;
                        if ( !$qpp_pricelist ) {
                            if ( $data['amount']['type'] == 'combined' ) {
                                // do nothing here
                            } else {
                                switch ( $data['amount']['type'] ) {
                                    case 'fixed':
                                        $content .= '<p class="input">' . $qpp['shortcodeamount'] . $c['b'] . qpp_format_amount( $curr, $qpp, $values['aftercoupon'] ) . $c['a'] . '</p><input type="hidden" id="qppamount' . $t . '" name="amount" value="' . esc_attr( $values['amount'] ) . '" />';
                                        break;
                                    default:
                                        $required = ( !qpp_get_element( $errors, 'amount', false ) ? ' class="required" ' : '' );
                                        $content .= qpp_nice_label(
                                            'amount' . $id,
                                            'amount',
                                            'text',
                                            $qpp['inputamount'],
                                            $label,
                                            $required . qpp_get_element( $errors, 'reference' ),
                                            ( $data['amount']['value'] > 0 ? $data['amount']['value'] : $qpp['inputamount'] )
                                        );
                                        break;
                                }
                            }
                        }
                    }
                }
                break;
            case 'field5':
                if ( $qpp['use_options'] ) {
                    $content .= '<p class="input">' . $qpp['optionlabel'] . '</p><p>';
                    $arr = explode( ",", $qpp['optionvalues'] );
                    $br = ( $qpp['inline_options'] ? '&nbsp;' : '<br>' );
                    if ( $qpp['optionselector'] == 'optionsdropdown' ) {
                        $content .= qpp_dropdown(
                            $arr,
                            $values,
                            'option1',
                            ''
                        );
                    } elseif ( $qpp['optionselector'] == 'optionscheckbox' ) {
                        $content .= qpp_checkbox(
                            $arr,
                            $values,
                            'option1',
                            $br
                        );
                    } else {
                        foreach ( $arr as $item ) {
                            $checked = '';
                            if ( $values['option1'] == $item ) {
                                $checked = 'checked';
                            }
                            if ( $item === reset( $arr ) ) {
                                $content .= '<input type="radio" style="margin:0; padding: 0; border: none" name="option1" value="' . esc_attr( $item ) . '" id="' . esc_attr( $item ) . '" checked><label for="' . esc_attr( $item ) . '"> ' . esc_html( $item ) . '</label>' . $br;
                            } else {
                                $content .= '<input type="radio" style="margin:0; padding: 0; border: none" name="option1" value="' . esc_attr( $item ) . '" id="' . esc_attr( $item ) . '" ' . $checked . '><label for="' . esc_attr( $item ) . '"> ' . esc_html( $item ) . '</label>' . $br;
                            }
                        }
                        $content .= '</p>';
                    }
                }
                break;
            case 'field6':
                break;
            case 'field7':
                if ( $qpp['useprocess'] ) {
                    $content .= '<p class="input" >' . $qpp['processblurb'];
                    // @Change
                    // @Add name='processing_type'
                    $content .= '<input type="hidden" name="processing_type" value="' . (( htmlentities( $qpp['processtype'] ) == 'processpercent' ? 'percent' : 'fixed' )) . '" />';
                    // @Add name='processing'
                    $content .= '<input type="hidden" name="processing" value="' . htmlentities( $qpp[$qpp['processtype']] ) . '" />';
                    $content .= '</p>';
                }
                break;
            case 'field8':
                if ( $qpp['captcha'] ) {
                    $required = ( !$errors['captcha'] ? ' class="required" ' : '' );
                    if ( !empty( $qpp['mathscaption'] ) ) {
                        $content .= '<p class="input">' . $qpp['mathscaption'] . '</p>';
                    }
                    $content .= '<p>' . esc_html( wp_strip_all_tags( $values['thesum'] ) ) . ' = <input type="text" ' . $required . ' style="width:3em;font-size:100%;' . $errors['captcha'] . '" label="Sum" name="maths"  value="' . esc_attr( $values['maths'] ) . '"></p> 
                <input type="hidden" name="answer" value="' . esc_attr( wp_strip_all_tags( $values['answer'] ) ) . '" />
                <input type="hidden" name="thesum" value="' . esc_attr( wp_strip_all_tags( $values['thesum'] ) ) . '" />';
                }
                break;
            case 'field9':
                break;
            case 'field10':
                if ( $qpp['useterms'] ) {
                    if ( $qpp['termspage'] ) {
                        $target = ' target="blank" ';
                    }
                    $required = ( !$errors['useterms'] ? 'border:' . $style['required-border'] . ';' : ' style="' . $errors['useterms'] . '"' );
                    $color = ( $errors['useterms'] ? ' style="color:' . $style['error-colour'] . ';" ' : '' );
                    $content .= '<p class="input">
                <input type="checkbox" style="margin:0; padding: 0;width:auto;" name="termschecked" value="checked" ' . (( qpp_get_element( $values, 'termschecked' ) ? 'checked' : '' )) . '>
                &nbsp;';
                    if ( $qpp['termsurl'] ) {
                        $content .= '<a class="qpp-terms" href="' . $qpp['termsurl'] . '"' . $target . '>' . $qpp['termsblurb'] . '</a></p>';
                    } else {
                        $content .= '<span class="qpp-terms">' . $qpp['termsblurb'] . '</span></p>';
                    }
                }
                break;
            case 'field11':
                if ( $qpp['useblurb'] ) {
                    $content .= '<p>' . $qpp['extrablurb'] . '</p>';
                }
                break;
            case 'field12':
                break;
            case 'field13':
                if ( $qpp['useaddress'] ) {
                    $content .= '<p>' . $qpp['addressblurb'] . '</p>';
                    $arr = array(
                        'firstname',
                        'lastname',
                        'email',
                        'address1',
                        'address2',
                        'city',
                        'state',
                        'zip',
                        'country',
                        'night_phone_b'
                    );
                    foreach ( $arr as $item ) {
                        if ( $address[$item] ) {
                            if ( 'country' != $item ) {
                                $required = ( ($address['r' . $item] ?? false) && !$errors[$item] ? ' class="required" ' : '' );
                                $content .= qpp_nice_label(
                                    $item . $id,
                                    $item,
                                    'text',
                                    $address[$item] ?? '',
                                    $label,
                                    $required . ($errors[$item] ?? ''),
                                    $values[$item] ?? ''
                                );
                                //$content .='<p><input type="text" id="'.$item.'" name="'.$item.'" '..' value="'.$values[$item].'" rel="' . $values[$item] . '" onfocus="qppclear(this, \'' . $values[$item] . '\')" onblur="qpprecall(this, \'' . $values[$item] . '\')"/></p>';
                            } else {
                                $locales = Utilities::get_instance()->get_paypal_locales();
                                if ( !isset( $address['permitted_country'] ) || empty( $address['permitted_country'] ) ) {
                                    $address['permitted_country'] = array_keys( $locales );
                                }
                                $countries = '';
                                foreach ( $address['permitted_country'] as $code ) {
                                    $sel = '';
                                    if ( isset( $address['default_country'] ) && $code == $address['default_country'] ) {
                                        $sel = 'selected';
                                    }
                                    $countries .= '<option value="' . $code . '" ' . $sel . '>' . $locales[$code]['region'] . '</option>';
                                }
                                if ( !isset( $address['default_country'] ) || empty( $address['default_country'] ) ) {
                                    $first_option = '<option value="" disabled selected>' . $address[$item] . '</option>';
                                }
                                $content .= '
<div class="qpp_nice_label qpp_label_blur">
							<select name="country">
							' . $first_option . $countries . '
							
    </select>
    </div>';
                            }
                        }
                    }
                }
                break;
            case 'field14':
                if ( $qpp['usetotals'] ) {
                    // Class rather than only an inline style, so the row can be kept
                    // on one line. Themes that widen inputs were breaking the
                    // currency symbol away from the figure.
                    $content .= '<p class="qpp-total" style="font-weight:bold;">' . $qpp['totalsblurb'] . ' ' . $c['b'] . '<input type="text" id="qpptotal" name="total" value="0.00" readonly="readonly" />' . $c['a'] . '</p>';
                } else {
                    $content .= '<input type="hidden" id="qpptotal" name="total"  />';
                }
                break;
            case 'field16':
                if ( qpp_get_element( $qpp, 'useemail' ) && !$qpp['useaddress'] ) {
                    $requiredemail = ( !qpp_get_element( $errors, 'useemail' ) && $qpp['ruseemail'] ? ' class="required" ' : '' );
                    $content .= qpp_nice_label(
                        'email' . $id,
                        'email',
                        'text',
                        $qpp['emailblurb'],
                        $label,
                        $requiredemail . qpp_get_element( $errors, 'email' ),
                        qpp_get_element( $values, 'email' )
                    );
                    // $content .= '<input type="text" id="email" name="email"'.$requiredstock.$errors['email'].'value="' . $values['email'] . '" rel="' . $values['email'] . ' "onfocus="qppclear(this, \'' . $values['email'] . '\')" onblur="qpprecall(this, \'' . $values['email'] . '\')"/>';
                }
                break;
            case 'field17':
                if ( $qpp['use_message'] ) {
                    $requiredmessage = ( !qpp_get_element( $errors, 'yourmessage' ) && $qpp['ruse_message'] ? ' class="required" ' : '' );
                    $content .= qpp_nice_label(
                        'yourmessage' . $id,
                        'yourmessage',
                        'textarea',
                        $qpp['messagelabel'],
                        $label,
                        $requiredmessage . qpp_get_element( $errors, 'use_message' ),
                        $values['yourmessage']
                    );
                    // $content .= '<textarea rows="4" name="yourmessage" '.$requiredmessage.$errors['use_message'].' onblur="if (this.value == \'\') {this.value = \''.$values['yourmessage'].'\';}" onfocus="if (this.value == \''.$values['yourmessage'].'\') {this.value = \'\';}" />' . stripslashes($values['yourmessage']) . '</textarea>';
                }
                break;
            case 'field18':
                break;
            case 'field19':
                break;
            case 'field21':
                if ( $qpp['use_cf'] ) {
                    $requiredcf = ( !$errors['use_cf'] && $qpp['ruse_cf'] ? ' class="required" ' : '' );
                    $content .= qpp_nice_label(
                        'cf' . $id,
                        'cf',
                        'text',
                        $qpp['cflabel'],
                        $label,
                        $requiredcf . $errors['use_cf'],
                        $values['cf']
                    );
                }
                break;
            case 'field22':
                if ( $qpp['use_consent'] ) {
                    $required = ( !$errors['use_constent'] && $qpp['ruse_consent'] ? 'required' : '' );
                    $content .= '<p class="input ' . esc_attr( $required ) . '">
                <input ' . esc_attr( $required ) . ' type="checkbox" name="consent" value="checked" ' . (( qpp_get_element( $values, 'consent' ) ? 'checked' : '' )) . '>
                &nbsp;' . $qpp['consentlabel'] . '</p>';
                }
                break;
        }
    }
    $content .= '<input type="hidden" name="multiples" value="' . $qpp_multiples . '" />';
    $caption = $qpp['submitcaption'];
    $stripe_settings = qpp_get_stored_stripe();
    $stripe_live = 'checked' === $stripe_settings['enable'] && '' !== $stripe_settings['secret_key'];
    $button_image = qpp_resolve_button_url( $style['submit-button'] );
    if ( !qpp_button_is_usable( $button_image, $stripe_live ) ) {
        $button_image = '';
    }
    if ( $button_image ) {
        $content .= '<p class="submit pay-button"><input type="image" id="submitimage" alt="' . $caption . '" value="' . $caption . '" src="' . esc_url( $button_image ) . '" name="' . esc_attr( 'qppsubmit' . $id ) . '" /></p>';
    } else {
        $content .= '<p class="submit pay-button"><input type="submit" value="' . $caption . '" id="submit" name="' . esc_attr( 'qppsubmit' . $id ) . '" /></p>';
    }
    if ( $qpp['use_reset'] ) {
        $content .= '<p><input type="reset" value="' . $qpp['resetcaption'] . '" /></p>';
    }
    $content .= '<div id="qppchecking">' . $messages['validating'] . '</div>';
    if ( $from_admin_settings ) {
        $content .= wp_nonce_field(
            "qpp_admin_form_nonce",
            "qpp_admin_form_nonce",
            true,
            false
        );
    }
    $content .= '</form>' . "\r\t";
    wp_add_inline_script( 'qpp_script', 'to_list.push(' . wp_json_encode( '#frmPayment' . $t ) . ');', 'after' );
    $content .= "<div class='qpp-loading'>" . $send['waiting'] . "</div>";
    $content .= "<div class='qpp-validating-form'>" . $messages['validating'] . "</div>";
    $content .= "<div class='qpp-processing-form'>" . $messages['waiting'] . "</div>";
    if ( $qpp['paypal-url'] && $qpp['paypal-location'] == 'imagebelow' ) {
        $content .= '<img src="' . esc_url( $qpp['paypal-url'] ) . '" alt="" />';
    }
    $qpp_totals = (bool) $qpp['usetotals'];
    if ( $qpp_totals ) {
        wp_add_inline_script( 'qpp_script', 'to_totals.push(' . wp_json_encode( '#frmPayment' . $t ) . ');', 'after' );
    }
    $content .= '<div style="clear:both;"></div></div></div>' . "\r\t";
    echo wp_kses( $content, qpp_allowed_html() );
}

/**
 * Tags and attributes allowed in plugin generated markup.
 *
 * wp_kses_allowed_html( 'post' ) covers the text level markup but strips the
 * form controls the payment forms and settings screens are built from, so the
 * control elements are added back explicitly.
 *
 * @return array Allowed HTML, in wp_kses() format.
 */
/**
 * Cache busting version for one of the plugin's own assets.
 *
 * The plugin version is right for a released build. During development it is
 * not: the version does not move between edits, so a browser keeps serving the
 * stylesheet or script it already has and the change appears not to have
 * happened. Cost this an afternoon once already.
 *
 * With WP_DEBUG on the file's modification time is used instead, so an edit is
 * picked up on the next load. Production is unaffected.
 *
 * @param string $file Absolute path to the asset.
 *
 * @return string Version string for wp_enqueue_*.
 */
function qpp_asset_version(  $file  ) {
    if ( defined( 'WP_DEBUG' ) && WP_DEBUG && file_exists( $file ) ) {
        return (string) filemtime( $file );
    }
    return QUICK_PAYPAL_PAYMENTS_VERSION;
}

function qpp_allowed_html() {
    $kses_defaults = wp_kses_allowed_html( 'post' );
    $form_elements = array(
        'form'     => array(
            'class'   => true,
            'method'  => true,
            'action'  => true,
            'enctype' => true,
            'id'      => true,
            'name'    => true,
            'target'  => true,
        ),
        'select'   => array(
            'class'    => true,
            'name'     => true,
            'style'    => true,
            'id'       => true,
            'disabled' => true,
            'required' => true,
            'multiple' => true,
        ),
        'option'   => array(
            'id'       => true,
            'class'    => true,
            'value'    => true,
            'style'    => true,
            'selected' => true,
            'disabled' => true,
            'required' => true,
            'multiple' => true,
        ),
        'input'    => array(
            'id'               => true,
            'class'            => true,
            'name'             => true,
            'type'             => true,
            'value'            => true,
            'style'            => true,
            'data-default'     => true,
            'data-rangeslider' => true,
            'data-target'      => true,
            'data-title'       => true,
            'min'              => true,
            'max'              => true,
            'step'             => true,
            'placeholder'      => true,
            'size'             => true,
            'checked'          => true,
            'src'              => true,
            'alt'              => true,
            'disabled'         => true,
            'required'         => true,
            'autocomplete'     => true,
        ),
        'textarea' => array(
            'id'           => true,
            'class'        => true,
            'name'         => true,
            'type'         => true,
            'value'        => true,
            'style'        => true,
            'data-default' => true,
            'placeholder'  => true,
            'disabled'     => true,
            'required'     => true,
        ),
        'output'   => array(
            'id'    => true,
            'class' => true,
            'style' => true,
        ),
        'button'   => array(
            'id'          => true,
            'class'       => true,
            'name'        => true,
            'type'        => true,
            'value'       => true,
            'style'       => true,
            'data-target' => true,
            'data-title'  => true,
            'data-value'  => true,
            'disabled'    => true,
        ),
        'img'      => array(
            'id'    => true,
            'class' => true,
            'src'   => true,
            'alt'   => true,
            'style' => true,
        ),
    );
    return array_merge( $kses_defaults, $form_elements );
}

/**
 * Run plugin generated markup through wp_kses() with the plugin's allowed tags.
 *
 * @param string $html Markup to filter.
 *
 * @return string Filtered markup.
 */
function qpp_kses_forms(  $html  ) {
    return wp_kses( $html, qpp_allowed_html() );
}

function qpp_reference_choice(  $type, $data  ) {
    $choices = $data['reference']['options'];
    $set = $data['reference']['value'];
    $currency = $data['currency'];
    $combined = $data['combined'];
    $returning = '';
    switch ( $type ) {
        case 'refdropdown':
            $returning .= "<select name='reference'>";
            foreach ( $choices as $v ) {
                $value = trim( implode( '&', $v ) );
                if ( $combined ) {
                    $display = $v['name'] . ' (' . $currency['b'] . $v['value'] . $currency['a'] . ')';
                } else {
                    $display = $value;
                }
                $selected = ( $value == $set ? ' selected=\'selected\'' : '' );
                $returning .= '<option value="' . esc_attr( $value ) . '"' . $selected . '>' . esc_html( $display ) . '</option>';
            }
            $returning .= "</select>";
            break;
        default:
            $returning = '';
            foreach ( $choices as $v ) {
                $value = trim( implode( '&', $v ) );
                if ( $combined ) {
                    $display = $v['name'] . ' (' . $currency['b'] . $v['value'] . $currency['a'] . ')';
                } else {
                    $display = $value;
                }
                $selected = ( $value == $set ? ' checked=\'checked\'' : '' );
                if ( $type == 'refradio' ) {
                    $returning .= '<p>';
                }
                $returning .= '<label>' . '<input type="radio" style="margin:0; padding: 0; border:none;width:auto;" name="reference" value="' . esc_attr( $value ) . '"' . $selected . '>' . esc_html( $display ) . '</label>';
                if ( $type == 'refradio' ) {
                    $returning .= '</p>';
                }
            }
            break;
    }
    $returning .= '<input type="hidden" name="combine" value="' . (( $combined ? 'checked' : '' )) . '" />';
    return $returning;
}

function qpp_dropdown(
    $arr,
    $values,
    $name,
    $blurb,
    $combine = false
) {
    global $quick_paypal_payments_fs;
    $content = '';
    if ( $blurb ) {
        $content = '<p class="payment" >' . $blurb . '</p>';
    }
    $content .= '<select name="' . esc_attr( $name ) . '">';
    $qpp_combined = false;
    if ( !$qpp_combined ) {
        foreach ( $arr as $item ) {
            $selected = '';
            if ( $values[$name] == $item ) {
                $selected = 'selected';
            }
            $content .= '<option value="' . esc_attr( $item ) . '" ' . $selected . '>' . esc_html( $item ) . '</option>' . "\r\t";
        }
    }
    $content .= '</select>' . "\r\t";
    return $content;
}

function qpp_checkbox(
    $arr,
    $values,
    $name,
    $br
) {
    $content = '<p class="input">';
    foreach ( $arr as $item ) {
        $checked = '';
        if ( $values[$name . '_' . str_replace( ' ', '', $item )] == $item ) {
            $checked = 'checked';
        }
        $content .= '<label><input type="checkbox" style="margin:0; padding: 0; border: none" name="' . esc_attr( $name . '_' . str_replace( ' ', '', $item ) ) . '" value="' . esc_attr( $item ) . '" ' . $checked . '> ' . esc_html( $item ) . '</label>' . $br;
    }
    $content .= '</p>';
    return $content;
}

function qpp_explode_by_semicolon(  $_  ) {
    return explode( ';', $_ );
}

function qpp_postage(  $qpp, $check, $quantity  ) {
    global $quick_paypal_payments_fs;
    $packing = '';
    return $packing;
}

function qpp_format_amount(  $currency, $qpp, $amount  ) {
    $curr = ( $currency == '' ? 'USD' : $currency );
    // Empty string rather than 0, because the branch below tests it for truth.
    $d = ( qpp_paypal_decimals( $curr ) ? '2' : '' );
    if ( !$d ) {
        $check = preg_replace( '/[^.0-9]/', '', $amount );
        $check = intval( $check );
    } elseif ( $qpp['currency_seperator'] == 'comma' && strpos( $amount, ',' ) ) {
        $check = preg_replace( '/[^,0-9]/', '', $amount );
        $check = str_replace( ',', '.', $check );
        $check = number_format(
            $check,
            $d,
            '.',
            ''
        );
    } else {
        $check = preg_replace( '/[^.0-9]/', '', $amount );
        $check = number_format(
            (float) $check,
            $d,
            '.',
            ''
        );
    }
    return $check;
}

function qpp_verify_form(
    &$v,
    &$errors,
    $form,
    $sc
) {
    global $quick_paypal_payments_fs;
    global $qpp_attributes;
    $qpp_attributes[$form] = $sc;
    $data = qpp_collect_data( $form );
    $qpp = qpp_get_stored_options( $form );
    $address = qpp_get_stored_address( $form );
    $check = preg_replace( '/[^.,0-9]/', '', $v['amount'] );
    /*
     * The email is checked as typed, before it is cleaned: cleaning turns
     * some invalid input into an address that looks valid. One address or
     * none; anything else is an error and is never stored or sent to.
     */
    $typed_email = ( isset( $v['email'] ) ? trim( (string) $v['email'] ) : '' );
    if ( '' !== $typed_email && $typed_email !== qpp_get_element( $qpp, 'emailblurb' ) && $typed_email !== qpp_get_element( $address, 'email' ) && '' === qpp_valid_buyer_email( $typed_email ) ) {
        $errors['email'] = 'error';
        $v['email'] = '';
    }
    $arr = array(
        'amount'      => 'absint',
        'reference'   => 'sanitize_text_field',
        'quantity'    => 'sanitize_text_field',
        'stock'       => 'sanitize_text_field',
        'email'       => 'sanitize_email',
        'yourmessage' => 'sanitize_textarea_field',
    );
    foreach ( $arr as $item => $func ) {
        if ( !isset( $v[$item] ) ) {
            $v[$item] = '';
        } else {
            if ( function_exists( $func ) ) {
                $v[$item] = $func( $v[$item] );
            } else {
                wp_die( esc_html( 'Function ' . $func . ' does not exist' ) );
            }
        }
    }
    $v['yourmessage'] = nl2br( $v['yourmessage'] );
    /*
    	Edit: More precise quantity checking
    */
    if ( $qpp['use_quantity'] ) {
        /*
         * The maximum is scraped out of the message shown to the customer, which
         * is the only place it is stored. A merchant who writes the limit in
         * words, or translates the message, leaves no digits to find, and an
         * empty string compares as lower than any quantity, so every submission
         * failed with no way to see why. No digits now means no limit.
         */
        $max = preg_replace( '/[^0-9]/', '', $qpp['quantitymaxblurb'] );
        if ( is_numeric( $v['quantity'] ) && $v['quantity'] >= 1 ) {
            if ( $qpp['quantitymax'] && '' !== $max ) {
                if ( (int) $max < (float) $v['quantity'] ) {
                    $errors['quantity'] = 'error';
                }
            }
        } else {
            // is not a number or is 0
            $errors['quantity'] = 'error';
        }
    }
    // This should be easy
    // Make sure the amount is valid
    if ( !$qpp['use_multiples'] ) {
        if ( $data['amount']['type'] == 'combined' ) {
            // Make sure the amount and reference exist as an option
            $dRef = $data['reference']['value'];
            $errors['reference'] = 'error';
            foreach ( $data['reference']['options'] as $obj ) {
                if ( trim( implode( '&', $obj ) ) == trim( $dRef ) ) {
                    $errors['reference'] = '';
                }
            }
        } else {
            // Validate reference
            $errors['reference'] = 'error';
            switch ( $data['reference']['type'] ) {
                case 'text':
                    if ( $data['reference']['value'] == $data['reference']['default'] ) {
                        $errors['reference'] = '';
                    }
                    break;
                case 'input':
                    if ( $data['reference']['value'] != $data['reference']['default'] ) {
                        $errors['reference'] = '';
                    }
                    break;
                case 'choice':
                    foreach ( $data['reference']['options'] as $obj ) {
                        if ( $obj['name'] == $data['reference']['value'] ) {
                            $errors['reference'] = '';
                        }
                    }
                    break;
            }
            // Validate amount
            $currency = qpp_get_stored_curr();
            $currency = qpp_ensure_currency( $currency, $form );
            $errors['amount'] = 'error';
            $minamount = 1.0E-5;
            switch ( $data['amount']['type'] ) {
                case 'fixed':
                    if ( $data['amount']['value'] == (float) qpp_format_amount( $currency[$form], $qpp, $data['amount']['value'] ) ) {
                        if ( $data['amount']['value'] >= $minamount ) {
                            $errors['amount'] = '';
                        }
                    }
                    break;
                case 'input':
                    if ( $data['amount']['value'] == (float) qpp_format_amount( $currency[$form], $qpp, $data['amount']['value'] ) ) {
                        if ( $data['amount']['value'] >= $minamount ) {
                            $errors['amount'] = '';
                        }
                    }
                    break;
                case 'choice':
                    if ( $data['other']['toggled'] && $data['other']['use'] == true ) {
                        if ( $data['other']['value'] < $minamount ) {
                            $errors['amount'] = 'error';
                            break;
                        }
                        if ( $data['other']['value'] > 0 && $data['other']['value'] != $data['other']['instruction'] ) {
                            $errors['amount'] = '';
                        }
                    } else {
                        foreach ( $data['amount']['values'] as $obj ) {
                            if ( $data['amount']['received'] == $data['amount']['value'] ) {
                                $errors['amount'] = '';
                            }
                        }
                    }
                    break;
            }
        }
    }
    if ( $qpp['captcha'] == 'checked' ) {
        $v['maths'] = wp_strip_all_tags( $v['maths'] );
        if ( !qpp_captcha_answer_ok( $v['maths'], $v['answer'] ) ) {
            $errors['captcha'] = 'error';
        }
    }
    if ( $qpp['useterms'] && !$v['termschecked'] ) {
        $errors['useterms'] = 'error';
    }
    if ( $qpp['useaddress'] ) {
        $arr = array(
            'email',
            'firstname',
            'lastname',
            'address1',
            'address2',
            'city',
            'state',
            'zip',
            'country',
            'night_phone_b'
        );
        foreach ( $arr as $item ) {
            $v[$item] = sanitize_text_field( $v[$item] );
            if ( $address['r' . $item] && ($v[$item] == $address[$item] || empty( $v[$item] )) ) {
                $errors[$item] = 'error';
            }
        }
    }
    if ( !qpp_get_element( $qpp, 'fixedstock' ) && qpp_get_element( $qpp, 'use_stock' ) && qpp_get_element( $qpp, 'ruse_stock' ) && ($v['stock'] == qpp_get_element( $qpp, 'stocklabel' ) || empty( $v['stock'] )) ) {
        $errors['use_stock'] = 'error';
    }
    $match = preg_match( "/^[a-zA-Z]{6}[0-9]{2}[a-zA-Z][0-9]{2}[a-zA-Z][0-9]{3}[a-zA-Z]\$/", $v['cf'] );
    if ( $qpp['use_cf'] && $qpp['ruse_cf'] && ($v['cf'] == $qpp['cflabel'] || empty( $v['cf'] ) || $match == false) ) {
        $errors['use_cf'] = 'error';
    }
    if ( $qpp['use_consent'] && $qpp['ruse_consent'] && empty( $v['consent'] ) ) {
        $errors['consent'] = 'error';
    }
    if ( $qpp['use_message'] && $qpp['ruse_message'] && ($v['yourmessage'] == $qpp['messagelabel'] || empty( $v['yourmessage'] )) ) {
        $errors['use_message'] = 'error';
    }
    if ( $qpp['useemail'] && $qpp['ruseemail'] && ($v['email'] == $qpp['emailblurb'] || empty( $v['email'] )) ) {
        $errors['email'] = 'error';
    }
    $errors = array_filter( $errors );
    return count( $errors ) == 0;
}

function qpp_process_values(
    $values,
    $id,
    $combine,
    $itemamount
) {
    /** @var \Freemius $quick_paypal_payments_fs Freemius global object. */
    global $quick_paypal_payments_fs;
    $currency = qpp_get_stored_curr();
    $currency = qpp_ensure_currency( $currency, $id );
    $qpp = qpp_get_stored_options( $id );
    $coupon = qpp_get_stored_coupon( $id );
    $address = qpp_get_stored_address( $id );
    if ( $values['srt'] ) {
        $qpp['recurringhowmany'] = $values['srt'];
    }
    /*
     * The order token is what the IPN listener matches an incoming payment to,
     * so it has to be unguessable. mt_rand() is seedable and predictable from a
     * handful of observed values, so use WordPress's CSPRNG-backed generator.
     */
    $custom = ( isset( $qpp['custom'] ) && !empty( $qpp['custom'] ) ? $qpp['custom'] : wp_generate_password( 32, false ) );
    /*
     * itemamount may raise the unit price, never lower it. Compare the parsed
     * number: compared raw, PHP 8 ordered a string like 'z0.01' above 250 and
     * the parse then charged 0.01.
     */
    $amount = (float) $values['items'][0]['amount'];
    if ( $itemamount ) {
        $requested = (float) qpp_format_amount( $currency[$id], $qpp, $itemamount );
        if ( $requested >= $amount ) {
            $amount = $requested;
        }
    }
    $quantity = (float) (( $values['items'][0]['quantity'] < 1 ? '1' : wp_strip_all_tags( $values['items'][0]['quantity'] ) ));
    $percent = $fixedpostage = $percentpostage = 0;
    $handling = $percentpostage + $fixedpostage;
    $multiple_handling = 0;
    $multiple_packing = 0;
    $combined_total = qpp_get_total( $values['items'] );
    $qpp_multiples = false;
    if ( !$qpp_multiples ) {
        if ( isset( $handling ) ) {
            $multiple_handling = $handling;
        }
    }
    if ( isset( $qpp['stock'] ) && $qpp['stock'] == $values['stock'] && !$qpp['fixedstock'] ) {
        $values['stock'] = '';
    }
    $addr = array();
    $arr = array(
        'email',
        'firstname',
        'lastname',
        'address1',
        'address2',
        'city',
        'state',
        'zip',
        'country',
        'night_phone_b'
    );
    foreach ( $arr as $item ) {
        if ( $address[$item] == $values[$item] ) {
            $addr[$item] = '';
            $values[$item] = '';
        } else {
            $addr[$item] = $values[$item];
        }
    }
    // Coupons
    $c_array = array(
        'use' => false,
    );
    if ( $values['coupon'] ) {
        $c_array = $values['coupon'];
        $c_array['use'] = true;
    }
    if ( !isset( $combined ) ) {
        $combined = 0;
    }
    /*
     * A single product is billed as its unit price times the quantity, the
     * same figures the hand-off sends, so the order records what is charged.
     */
    $totalamount = ( $qpp['use_multiples'] ? (float) qpp_get_total( $values['items'] ) : round( $amount * $quantity, 2 ) );
    $returning = array(
        'reference'   => (string) $values['reference'],
        'custom'      => (string) $custom,
        'cost'        => (float) $amount,
        'quantity'    => (int) $quantity,
        'totalamount' => (float) $totalamount,
        'per_unit'    => !$qpp['use_multiples'] && !$qpp['userecurring'],
        'combined'    => (float) $combined,
        'handling'    => (float) $multiple_handling,
        'coupon'      => (object) $c_array,
        'address'     => (object) $addr,
        'items'       => (array) $values['items'],
    );
    /*
    	Apply coupon
    */
    return (object) $returning;
}

/**
 * What an order asks the buyer to pay: items, less any coupon, plus handling.
 *
 * @param object $payment From qpp_process_values().
 *
 * @return float
 */
function qpp_payment_amount_due(  $payment  ) {
    $due = (float) $payment->totalamount;
    if ( !empty( $payment->coupon->use ) ) {
        $discount = (float) $payment->coupon->value;
        if ( 'percent' == $payment->coupon->type ) {
            if ( !empty( $payment->per_unit ) ) {
                // A single product sends the rate per unit, and PayPal rounds
                // each unit's discount to the cent, so the order does the same.
                $discount = round( (float) $payment->cost * $discount * 0.01, 2 ) * (int) $payment->quantity;
            } else {
                $discount = $due * ($discount * 0.01);
            }
        }
        $due -= $discount;
    }
    return $due + (float) $payment->handling;
}

function qpp_process_form(
    $values,
    $id,
    $payment,
    $combine,
    $itemamount
) {
    /** @var \Freemius $quick_paypal_payments_fs Freemius global object. */
    global $quick_paypal_payments_fs;
    $currency = qpp_get_stored_curr();
    $currency = qpp_ensure_currency( $currency, $id );
    $qpp = qpp_get_stored_options( $id );
    $send = qpp_get_stored_send( $id );
    $auto = qpp_get_stored_autoresponder( $id );
    $coupon = qpp_get_stored_coupon( $id );
    $address = qpp_get_stored_address( $id );
    $style = qpp_get_stored_style( $id );
    $qpp_setup = qpp_get_stored_setup();
    $ipn = qpp_get_stored_ipn();
    $list = qpp_get_stored_mailinglist();
    $page_url = qpp_return_page_url( $id );
    $paypalurl = 'https://www.paypal.com/cgi-bin/webscr';
    if ( isset( $values['srt'] ) ) {
        if ( $values['srt'] ) {
            $qpp['recurringhowmany'] = $values['srt'];
        }
    }
    if ( isset( $send['customurl'] ) ) {
        if ( $send['customurl'] ) {
            $paypalurl = $send['customurl'];
        }
    }
    if ( isset( $qpp_setup['sandbox'] ) ) {
        if ( $qpp_setup['sandbox'] ) {
            $paypalurl = 'https://www.sandbox.paypal.com/cgi-bin/webscr';
        }
    }
    if ( isset( $send['thanksurl'] ) ) {
        if ( empty( $send['thanksurl'] ) ) {
            $send['thanksurl'] = $page_url;
        }
    }
    if ( isset( $send['cancelurl'] ) ) {
        if ( empty( $send['cancelurl'] ) ) {
            $send['cancelurl'] = $page_url;
        }
    }
    if ( isset( $send['target'] ) && $send['target'] == 'newpage' ) {
        $target = ' target="_blank" ';
    } else {
        $target = '';
    }
    $custom = $payment->custom;
    $email = ( isset( $send['email'] ) && !empty( $send['email'] ) ? $send['email'] : $qpp_setup['email'] );
    $payment = qpp_process_values(
        $values,
        $id,
        $combine,
        $itemamount
    );
    $values['amount'] = $payment->totalamount + $payment->handling;
    // Recomputing draws a new order token. Keep the caller's, which any coupon
    // use reserved at hand-off is held against (QPP-89).
    $payment->custom = $custom;
    $qpp_messages = get_option( 'qpp_messages' . $id );
    if ( !is_array( $qpp_messages ) ) {
        $qpp_messages = array();
    }
    $sentdate = time();
    if ( qpp_get_element( $qpp, 'stock' ) == qpp_get_element( $values, 'stock' ) && !qpp_get_element( $qpp, 'fixedstock', false ) ) {
        $values['stock'] = '';
    }
    /*
     * A coupon use is reserved at hand-off and taken when the order is paid: by
     * the IPN listener, by Stripe, or when the site owner marks it paid. An order
     * that is not stored can never be settled, so its reservation is turned into
     * a use now instead.
     */
    $qpp_store_order = !$qpp_setup['nostore'] || $values['consent'];
    if ( $qpp_store_order ) {
        $A = qpp_payment_amount_due( $payment );
        $qpp_messages[] = array(
            'field0'  => $sentdate,
            'field1'  => $payment->reference,
            'field2'  => $payment->quantity,
            'field3'  => $A,
            'field4'  => $values['stock'],
            'field5'  => $values['option1'],
            'field6'  => ( isset( $payment->coupon->code ) ? $payment->coupon->code : '' ),
            'field8'  => $payment->address->email,
            'field9'  => $payment->address->firstname,
            'field10' => $payment->address->lastname,
            'field11' => $payment->address->address1,
            'field12' => $payment->address->address2,
            'field13' => $payment->address->city,
            'field14' => $payment->address->state,
            'field15' => $payment->address->zip,
            'field16' => $payment->address->country,
            'field17' => $payment->address->night_phone_b,
            'field18' => $payment->custom,
            'field19' => $values['yourmessage'],
            'field20' => $values['datepicker'],
            'field21' => $values['cf'],
            'field22' => qpp_get_element( $values, 'consent' ),
        );
        update_option( 'qpp_messages' . $id, $qpp_messages, false );
    }
    if ( $auto['whenconfirm'] == 'aftersubmission' ) {
        qpp_send_confirmation( $values, $id );
    }
    $consent = '';
    if ( isset( $qpp['use_consent'] ) && 'checked' == $qpp['use_consent'] ) {
        if ( isset( $values['consent'] ) && 'checked' == $values['consent'] ) {
            if ( !empty( $qpp['consentpaypal'] ) ) {
                $consent = ' [ ' . $qpp['consentpaypal'] . ' ]';
            }
        } else {
            if ( !empty( $qpp['noconsentpaypal'] ) ) {
                $consent = ' [ ' . $qpp['noconsentpaypal'] . ' ]';
            }
        }
    }
    wp_add_inline_script( 'qpp_script', 'document.querySelector("#qpp_reload").scrollIntoView()' );
    /*
     * Every value is escaped for its attribute as it is placed. Callers still
     * pass the result through wp_kses(), but nothing here relies on that.
     */
    $content = '<span><h2 id="qpp_reload">' . wp_kses_post( $send['waiting'] ) . '</h2>

    <form action="' . esc_url( $paypalurl ) . '" method="post" name="frmCart" id="frmCart" ' . $target . '>
    <input type="hidden" name="custom" value="' . esc_attr( trim( $payment->custom ) ) . '"/>
    <input type="hidden" name="tax" value="0.00">
    <input type="hidden" name="bn" value="quickplugins_SP">
    <input type="hidden" name="business" value="' . esc_attr( trim( $email ) ) . '">
    <input type="hidden" name="return" value="' . esc_url( trim( $send['thanksurl'] ) ) . '">
    <input type="hidden" name="cancel_return" value="' . esc_url( trim( $send['cancelurl'] ) ) . '">
    <input type="hidden" name="currency_code" value="' . esc_attr( trim( substr( $currency[$id], 0, 3 ) ) ) . '">';
    if ( $qpp_setup['image_url'] ) {
        $content .= '<input type="hidden" name="image_url" value="' . esc_url( $qpp_setup['image_url'] ) . '">';
    }
    /*
     * A subscription bills one amount each period, so a recurring form with
     * several products is sent as one item at the order total, never as a cart.
     */
    $qpp_multiples = false;
    if ( !$qpp_multiples ) {
        $content .= '<input type="hidden" name="item_name" value="' . esc_attr( substr( trim( wp_strip_all_tags( preg_replace( '#\\s*</?br\\s*/?>\\s*#i', '; ', $payment->reference ) ), '; ' ), 0, 127 ) . $consent ) . '"/>';
    }
    $ipn_listener = ( $ipn['listener'] ? $ipn['listener'] : $ipn['default'] );
    if ( 'checked' === $ipn['ipn'] ) {
        $content .= '<input type="hidden" name="notify_url" value="' . esc_url( $ipn_listener ) . '">';
    }
    $qpp_cmd = '_xclick';
    $content .= '<input type="hidden" name="cmd" value="' . esc_attr( $qpp_cmd ) . '">';
    if ( $qpp['use_stock'] ) {
        $content .= '<input type="hidden" name="item_number" value="' . esc_attr( substr( wp_strip_all_tags( $values['stock'] ), 0, 127 ) ) . '">';
    }
    $multi_p_s = '';
    $multi_p_h = '';
    $qpp_recurring = false;
    if ( !$qpp_recurring ) {
        if ( !$qpp['use_multiples'] ) {
            $content .= '<input type="hidden" name="quantity" value="' . esc_attr( $payment->quantity ) . '">
			<input type="hidden" name="amount" value="' . esc_attr( $payment->cost ) . '">';
            // Apply coupon
            if ( $payment->coupon->use ) {
                $name = 'discount_amount';
                if ( $payment->coupon->type == 'percent' ) {
                    $content .= '<input type="hidden" name="discount_rate" value="' . esc_attr( $payment->coupon->value ) . '" />';
                    $content .= '<input type="hidden" name="discount_rate2" value="' . esc_attr( $payment->coupon->value ) . '" />';
                } else {
                    $content .= '<input type="hidden" name="' . $name . '" value="' . esc_attr( $payment->coupon->value ) . '" />';
                }
            }
        }
        if ( $qpp['use_options'] ) {
            $content .= '<input type="hidden" name="on0" value="' . esc_attr( substr( wp_strip_all_tags( $qpp['optionlabel'] ), 0, 64 ) ) . '" />
            <input type="hidden" name="os0" value="' . esc_attr( substr( wp_strip_all_tags( $values['option1'] ), 0, 64 ) ) . '" />';
        }
        $qpp_postage = false;
        if ( !$qpp_postage ) {
            $content .= '<input type="hidden" name="handling' . $multi_p_h . '" value="0.00">';
        }
    }
    if ( isset( $send['use_lc'] ) && $send['use_lc'] ) {
        $content .= '<input type="hidden" name="lc" value="' . esc_attr( substr( wp_strip_all_tags( $send['lc'] ), 0, 2 ) ) . '">
        <input type="hidden" name="country" value="' . esc_attr( substr( wp_strip_all_tags( $send['lc'] ), 0, 2 ) ) . '">';
    }
    if ( $qpp['useaddress'] ) {
        $arr = array(
            'email',
            'firstname',
            'lastname',
            'address1',
            'address2',
            'city',
            'state',
            'zip',
            'country',
            'night_phone_b'
        );
        foreach ( $arr as $item ) {
            if ( $payment->address->{$item} && $address[$item] != $payment->address->{$item} ) {
                $content .= '<input type="hidden" name="' . esc_attr( $item ) . '" value="' . esc_attr( wp_strip_all_tags( $payment->address->{$item} ) ) . '">';
            }
        }
    }
    $content .= '</form>';
    if ( defined( 'QPP_PAYPAL_DEBUG' ) && QPP_PAYPAL_DEBUG ) {
        //  echo 'DEBUG';
    }
    if ( isset( $ipn['ipn'] ) && $ipn['ipn'] == 'checked' ) {
        global $qpp_current_custom;
        $qpp_current_custom = $payment->custom;
    }
    return $content;
}

/**
 * Where PayPal or Stripe sends the buyer back to when the form sets no thanks
 * or cancel page: the page holding the form, from the signed shortcode
 * attributes, or the home page when that is not known.
 *
 * @param string $form Form name.
 *
 * @return string
 */
function qpp_return_page_url(  $form  ) {
    global $qpp_attributes;
    $post = ( isset( $qpp_attributes[$form]['post'] ) ? absint( $qpp_attributes[$form]['post'] ) : 0 );
    if ( !$post && !wp_doing_ajax() ) {
        $post = absint( get_the_ID() );
    }
    $url = ( $post ? get_permalink( $post ) : false );
    return ( $url ? $url : home_url( '/' ) );
}

function qpp_currency(  $id  ) {
    $currency = qpp_get_stored_curr();
    $currency = qpp_ensure_currency( $currency, $id );
    $c = array();
    $c['a'] = $c['b'] = '';
    if ( !isset( $currency[$id] ) ) {
        $currency[$id] = 0;
    }
    // Carried alongside the symbols so callers can format to the right number
    // of decimal places without looking the currency up again.
    $c['code'] = strtoupper( substr( (string) $currency[$id], 0, 3 ) );
    $before = array(
        'USD' => '&#x24;',
        'CDN' => '&#x24;',
        'EUR' => '&euro;',
        'GBP' => '&pound;',
        'JPY' => '&yen;',
        'AUD' => '&#x24;',
        'BRL' => 'R&#x24;',
        'HKD' => '&#x24;',
        'ILS' => '&#x20aa;',
        'MXN' => '&#x24;',
        'NZD' => '&#x24;',
        'PHP' => '&#8369;',
        'SGD' => '&#x24;',
        'TWD' => 'NT&#x24;',
        'TRY' => '&pound;',
    );
    $after = array(
        'CZK' => 'K&#269;',
        'DKK' => 'Kr',
        'HUF' => 'Ft',
        'MYR' => 'RM',
        'NOK' => 'kr',
        'PLN' => 'z&#322',
        'RUB' => '&#1056;&#1091;&#1073;',
        'SEK' => 'kr',
        'CHF' => 'CHF',
        'THB' => '&#3647;',
    );
    foreach ( $before as $item => $key ) {
        if ( $item == $currency[$id] ) {
            $c['b'] = $key;
        }
    }
    foreach ( $after as $item => $key ) {
        if ( $item == $currency[$id] ) {
            $c['a'] = $key;
        }
    }
    return $c;
}

function qpp_sanitize(  $array_or_string  ) {
    if ( is_string( $array_or_string ) ) {
        $array_or_string = sanitize_text_field( $array_or_string );
    } elseif ( is_array( $array_or_string ) ) {
        foreach ( $array_or_string as $key => &$value ) {
            if ( is_array( $value ) ) {
                $value = qpp_sanitize( $value );
            } else {
                $value = sanitize_text_field( $value );
            }
        }
    }
    return $array_or_string;
}

function qpp_register_widget() {
    register_widget( 'qpp_Widget' );
}

add_action( 'widgets_init', 'qpp_register_widget' );
class qpp_widget extends WP_Widget {
    public function __construct() {
        parent::__construct( 
            'qpp_widget',
            // Base ID
            __( 'Paypal Payments', 'quick-paypal-payments' ),
            // Name
            array(
                'description' => __( 'Add paypal payment form to your sidebar', 'quick-paypal-payments' ),
            )
         );
    }

    public function widget( $args, $instance ) {
        extract( $args, EXTR_SKIP );
        // A widget placed but never saved has no settings yet.
        $instance = wp_parse_args( (array) $instance, array(
            'amount' => '',
            'id'     => '',
            'form'   => '',
        ) );
        $id = $instance['id'];
        $amount = $instance['amount'];
        $form = $instance['form'];
        echo wp_kses( qpp_loop( $instance ), qpp_allowed_html() );
    }

    public function update( $new_instance, $old_instance ) {
        $instance = $old_instance;
        $instance['id'] = $new_instance['id'];
        $instance['amount'] = $new_instance['amount'];
        $instance['form'] = $new_instance['form'];
        return $instance;
    }

    public function form( $instance ) {
        $instance = wp_parse_args( (array) $instance, array(
            'amount' => '',
            'id'     => '',
            'form'   => '',
        ) );
        $id = $instance['id'];
        $amount = $instance['amount'];
        $form = $instance['form'];
        $qpp_setup = qpp_get_stored_setup();
        ?>
        <h3>Select Form:</h3>
        <select class="widefat" name="<?php 
        echo esc_attr( $this->get_field_name( 'form' ) );
        ?>">
			<?php 
        $arr = explode( ",", $qpp_setup['alternative'] );
        foreach ( $arr as $item ) {
            if ( $item == '' ) {
                $showname = 'default';
                $item = '';
            } else {
                $showname = $item;
            }
            if ( $showname == $form || $form == '' ) {
                $selected = 'selected';
            } else {
                $selected = '';
            }
            ?>
                <option value="<?php 
            echo esc_attr( $item );
            ?>"
                        id="<?php 
            echo esc_attr( $this->get_field_id( 'form' ) );
            ?>" <?php 
            echo esc_attr( $selected );
            ?>><?php 
            echo esc_html( $showname );
            ?></option><?php 
        }
        ?>
        </select>

        <h3>Settings</h3>
        <p><label for="<?php 
        echo esc_attr( $this->get_field_id( 'id' ) );
        ?>">Payment Reference: <input class="widefat"
                                                                                             id="<?php 
        echo esc_attr( $this->get_field_id( 'id' ) );
        ?>"
                                                                                             name="<?php 
        echo esc_attr( $this->get_field_name( 'id' ) );
        ?>"
                                                                                             type="text"
                                                                                             value="<?php 
        echo esc_attr( $id );
        ?>"/></label>
        </p>
        <p><label for="<?php 
        echo esc_attr( $this->get_field_id( 'amount' ) );
        ?>">Amount: <input class="widefat"
                                                                                      id="<?php 
        echo esc_attr( $this->get_field_id( 'amount' ) );
        ?>"
                                                                                      name="<?php 
        echo esc_attr( $this->get_field_name( 'amount' ) );
        ?>"
                                                                                      type="text"
                                                                                      value="<?php 
        echo esc_attr( $amount );
        ?>"/></label>
        </p>
        <div class="notice notice-warning" style="display:block!important">
			<?php 
        esc_html_e( 'DEPRECATION NOTICE', 'quick-paypal-payments' );
        ?>
            <br/>
			<?php 
        esc_html_e( 'This is a legacy Widget and is limited in functionality and may be withdrawn in the future', 'quick-paypal-payments' );
        ?>
            <br/>
			<?php 
        esc_html_e( 'Replace with a shortcode e.g. [qpp form=myform]', 'quick-paypal-payments' );
        ?>
        </div>
        <p>To configure the payment form use the <a
                    href="'.get_admin_url().'options-general.php?page=quick-paypal-payments/quick-paypal-payments.php">Settings</a>
            page</p>
		<?php 
    }

}

function qpp_generate_css() {
    global $quick_paypal_payments_fs;
    $qpp_form = qpp_get_stored_setup();
    $arr = explode( ",", $qpp_form['alternative'] );
    $handle = $code = $font = $inputfont = $selectfont = $submitfont = $bg = $header = false;
    foreach ( $arr as $item ) {
        $corners = $input = $background = $paragraph = $submit = '';
        $style = qpp_get_stored_style( $item );
        $settings = qpp_get_stored_options( $item );
        if ( $item != '' ) {
            $id = '.' . $item;
        } else {
            $id = '.default';
        }
        if ( $style['font'] == 'plugin' ) {
            $font = "font-family: " . $style['text-font-family'] . "; font-size: " . $style['text-font-size'] . ";color: " . $style['text-font-colour'] . ";line-height:100%;";
            $inputfont = "font-family: " . $style['font-family'] . "; font-size: " . $style['font-size'] . "; color: " . $style['font-colour'] . ";";
            $selectfont = "font-family: " . $style['font-family'] . "; font-size: inherit; color: " . $style['font-colour'] . ";";
            $submitfont = "font-family: " . $style['font-family'];
            if ( $style['header-size'] || $style['header-colour'] ) {
                $header = ".qpp-style" . $id . " " . $style['header-type'] . " {font-size: " . $style['header-size'] . "; color: " . $style['header-colour'] . ";}";
            }
        }
        $input = ".qpp-style" . $id . " input[type=text], .qpp-style" . $id . " textarea {border: " . $style['input-border'] . ";" . $inputfont . ";height:auto;line-height:normal; " . $style['line_margin'] . ";}";
        $input .= ".qpp-style" . $id . " select {border: " . $style['input-border'] . ";" . $selectfont . ";height:auto;line-height:normal;}";
        $input .= ".qpp-style" . $id . " select option {color: " . $style['font-colour'] . ";}";
        $input .= ".qpp-style" . $id . " .qppcontainer input + label, .qpp-style" . $id . " .qppcontainer textarea + label {" . $inputfont . "}";
        $required = ".qpp-style" . $id . " input[type=text].required, .qpp-style" . $id . " textarea.required {border: " . $style['required-border'] . ";}";
        $paragraph = ".qpp-style" . $id . " p, .qpp-style" . $id . " .qpp-p-style, .qpp-style" . $id . " li {margin:4px 0 4px 0;padding:0;" . $font . ";}";
        if ( $style['submitwidth'] == 'submitpercent' ) {
            $submitwidth = 'width:100%;';
        }
        if ( $style['submitwidth'] == 'submitrandom' ) {
            $submitwidth = 'width:auto;';
        }
        if ( $style['submitwidth'] == 'submitpixel' ) {
            $submitwidth = 'width:' . $style['submitwidthset'] . ';';
        }
        if ( $style['submitposition'] == 'submitleft' ) {
            $submitposition = 'text-align:left;';
        } else {
            $submitposition = 'text-align:right;';
        }
        if ( $style['submitposition'] == 'submitmiddle' ) {
            $submitposition = 'margin:0 auto;text-align:center;';
        }
        $submitbutton = ".qpp-style" . $id . " p.submit {" . $submitposition . "}\n.qpp-style" . $id . " #submitimage {" . $submitwidth . "height:auto;overflow:hidden;}\n.qpp-style" . $id . " #submit, .qpp-style" . $id . " #submitimage {" . $submitwidth . "color:" . $style['submit-colour'] . ";background:" . $style['submit-background'] . ";border:" . $style['submit-border'] . ";" . $submitfont . ";font-size: inherit;text-align:center;}";
        $submithover = ".qpp-style" . $id . " #submit:hover {background:" . $style['submit-hover-background'] . ";}";
        $couponbutton = ".qpp-style" . $id . " #couponsubmit, .qpp-style" . $id . " #couponsubmit:hover{" . $submitwidth . "color:" . $style['coupon-colour'] . ";background:" . $style['coupon-background'] . ";border:" . $style['submit-border'] . ";" . $submitfont . ";font-size: inherit;margin: 3px 0px 7px;padding: 6px;text-align:center;}";
        if ( $style['border'] != 'none' ) {
            $border = ".qpp-style" . $id . " #" . $style['border'] . " {border:" . $style['form-border'] . ";}";
        }
        if ( $style['background'] == 'white' ) {
            $bg = "background:#FFF";
            $background = ".qpp-style" . $id . " div {background:#FFF;}";
        }
        if ( $style['background'] == 'color' ) {
            $background = ".qpp-style" . $id . " div {background:" . $style['backgroundhex'] . ";}";
            $bg = "background:" . $style['backgroundhex'] . ";";
        }
        if ( $style['backgroundimage'] ) {
            $background = ".qpp-style" . $id . " #" . $style['border'] . " {background: url('" . $style['backgroundimage'] . "');}";
        }
        $formwidth = preg_split( '#(?<=\\d)(?=[a-z%])#i', $style['width'] );
        if ( !isset( $formwidth[1] ) ) {
            $formwidth[1] = 'px';
        }
        if ( $style['widthtype'] == 'pixel' ) {
            $width = $formwidth[0] . $formwidth[1];
        } else {
            $width = '100%';
        }
        if ( $style['corners'] == 'round' ) {
            $corner = '5px';
        } else {
            $corner = '0';
        }
        $corners = ".qpp-style" . $id . " input[type=text], .qpp-style" . $id . " textarea, .qpp-style" . $id . " select, .qpp-style" . $id . " #submit, .qpp-style" . $id . " #couponsubmit {border-radius:" . $corner . ";}";
        if ( $style['corners'] == 'theme' ) {
            $corners = '';
        }
        $qpp_slider = false;
        if ( !$qpp_slider ) {
            $slider = '';
        }
        $code .= ".qpp-style" . $id . " {width:" . $width . ";max-width:100%; }" . $border . $corners . $header . $paragraph . $input . $required . $background . $submitbutton . $submithover . $couponbutton . $slider;
        $code .= '.qpp-style' . $id . ' input#qpptotal {color:' . $style['text-font-colour'] . ';font-weight:bold;font-size:inherit;padding: 0;margin-left:3px;border:none;' . $bg . '}';
        if ( $style['use_custom'] == 'checked' ) {
            $code .= $style['custom'];
        }
    }
    return $code;
}

function qpp_head_css() {
    $qpp_setup = qpp_get_stored_setup();
    $mode = ( $qpp_setup['sandbox'] ? 'SANDBOX' : 'PRODUCTION' );
    /*
     * The style tags are literals and the stylesheet body has already had any
     * markup removed by wp_strip_all_tags(). It cannot be escaped further:
     * esc_html() would encode the child combinator in selectors like
     * ".qpp-form > p" and quotes in rules like content: "", breaking the CSS.
     */
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated CSS, tags already stripped; HTML escaping would corrupt it.
    echo '<style type="text/css" media="screen">' . "\r\n" . wp_strip_all_tags( qpp_generate_css() ) . "\r\n" . '</style>';
}

function qpp_plugin_action_links(  $links, $file  ) {
    if ( $file == QUICK_PAYPAL_PAYMENTS_PLUGIN_FILE ) {
        $qpp_links = '<a href="' . get_admin_url() . 'options-general.php?page=quick-paypal-payments">' . __( 'Settings', 'quick-paypal-payments' ) . '</a>';
        array_unshift( $links, $qpp_links );
    }
    return $links;
}

function qpp_report(  $atts  ) {
    extract( shortcode_atts( array(
        'form' => '',
    ), $atts ) );
    // The table shows what buyers entered, so it is printed like the form.
    return qpp_inert_shortcodes( qpp_messagetable( qpp_sanitize_form_name( $form ), '', 'public' ) );
}

/**
 * The payments table.
 *
 * @param string $id      Form name, empty for the default form.
 * @param string $email   Non-empty when the table is being emailed.
 * @param string $context 'admin' or 'public'. An emailed table is 'email'
 *                        whatever is passed, since $email already says so.
 *
 * @return string
 */
function qpp_messagetable(  $id, $email, $context = 'admin'  ) {
    global $quick_paypal_payments_fs;
    if ( $email ) {
        $context = 'email';
    }
    /*
     * The public report lists orders without who placed them: no email, no
     * address and no coupon codes, whatever the admin list shows.
     */
    $public = 'public' === $context;
    $qpp_setup = qpp_get_stored_setup();
    $qpp_ipn = qpp_get_stored_ipn();
    $options = qpp_get_stored_options( $id );
    $message = get_option( 'qpp_messages' . $id );
    if ( !is_array( $message ) ) {
        $message = array();
    }
    $coupon = qpp_get_stored_coupon( $id );
    $messageoptions = qpp_get_stored_msg();
    $address = qpp_get_stored_address( $id );
    $c = qpp_currency( $id );
    $showthismany = '9999';
    $report = false;
    $dashboard = '';
    $coups = false;
    $content = $padding = $count = $arr = '';
    if ( $messageoptions['messageqty'] == 'fifty' ) {
        $showthismany = '50';
    }
    if ( $messageoptions['messageqty'] == 'hundred' ) {
        $showthismany = '100';
    }
    $title = $id;
    if ( $id == '' ) {
        $title = esc_html__( 'Default', 'quick-paypal-payments' );
    }
    if ( $options['fixedamount'] ) {
        $options['inputamount'] = ( $options['shortcodeamount'] ? $options['shortcodeamount'] : esc_html__( 'Amount', 'quick-paypal-payments' ) );
    }
    if ( !$email ) {
        $dashboard = '<div class="wrap"><div id="qpp-widget">';
    } else {
        $padding = 'cellpadding="5"';
    }
    $table_class = ( $email ? '' : ' class="qpp-payments widefat striped"' );
    $dashboard .= '<table cellspacing="0" ' . $padding . $table_class . '><thead><tr>';
    if ( !$email && !$public ) {
        $dashboard .= '<th></th>';
    }
    $dashboard .= '<th>' . esc_html__( 'Date Sent', 'quick-paypal-payments' ) . '</th>';
    foreach ( explode( ',', $options['sort'] ) as $name ) {
        $title = '';
        switch ( $name ) {
            case 'field1':
                $dashboard .= '<th>' . esc_html( $options['inputreference'] ) . '</th>';
                break;
            case 'field2':
                if ( !$options['use_multiples'] ) {
                    $dashboard .= '<th>' . esc_html( $options['quantitylabel'] ) . '</th>';
                }
                break;
            case 'field3':
                $dashboard .= '<th class="qpp-amount">' . esc_html__( 'Amount', 'quick-paypal-payments' ) . '</th>';
                break;
            case 'field4':
                if ( $options['use_stock'] ) {
                    $dashboard .= '<th>' . esc_html( $options['stocklabel'] ) . '</th>';
                }
                break;
            case 'field5':
                if ( $options['use_options'] ) {
                    $dashboard .= '<th>' . esc_html( $options['optionlabel'] ) . '</th>';
                }
                break;
            case 'field6':
                break;
            case 'field8':
                if ( !$public && ($options['useemail'] || $address['email']) ) {
                    $dashboard .= '<th>' . esc_html( $options['emailblurb'] ) . '</th>';
                }
                break;
            case 'field17':
                if ( $options['use_message'] ) {
                    $dashboard .= '<th>' . esc_html( $options['messagelabel'] ) . '</th>';
                }
                break;
            case 'field18':
                break;
            case 'field21':
                if ( $options['use_cf'] ) {
                    $dashboard .= '<th>' . esc_html( $options['cflabel'] ) . '</th>';
                }
                break;
            case 'field22':
                if ( $options['use_consent'] ) {
                    $dashboard .= '<th>' . esc_html__( 'Consent', 'quick-paypal-payments' ) . '</th>';
                }
                break;
        }
    }
    if ( $messageoptions['showaddress'] && !$public ) {
        $arr = array(
            'firstname',
            'lastname',
            'address1',
            'address2',
            'city',
            'state',
            'zip',
            'country',
            'night_phone_b'
        );
        foreach ( $arr as $item ) {
            $dashboard .= '<th>' . esc_html( $address[$item] ) . '</th>';
        }
    }
    /*
     * The public report shows no payment status at all, IPN or not: whether a
     * named person has paid is not for publishing. Without IPN, the admin and
     * emailed lists still get a status, worded for where they are read.
     */
    if ( 'public' !== $context ) {
        if ( $qpp_ipn['ipn'] ) {
            $dashboard .= '<th>' . esc_html( $qpp_ipn['title'] ) . '</th>';
        } else {
            $dashboard .= '<th>' . esc_html__( 'Payment status', 'quick-paypal-payments' ) . '</th>';
        }
    }
    $dashboard .= '</tr></thead><tbody>';
    if ( $messageoptions['messageorder'] == 'newest' ) {
        $i = count( $message ) - 1;
        $count = 0;
        foreach ( array_reverse( $message ) as $value ) {
            if ( $count < $showthismany ) {
                if ( $value['field0'] ) {
                    $report = 'messages';
                }
                $content .= qpp_messagecontent(
                    $id,
                    $value,
                    $options,
                    $c,
                    $messageoptions,
                    $address,
                    $arr,
                    $i,
                    $email,
                    $context
                );
                $count = $count + 1;
                $i--;
            }
        }
    } else {
        $i = 0;
        $count = 0;
        foreach ( $message as $value ) {
            if ( $count < $showthismany ) {
                if ( $value['field0'] ) {
                    $report = 'messages';
                }
                $content .= qpp_messagecontent(
                    $id,
                    $value,
                    $options,
                    $c,
                    $messageoptions,
                    $address,
                    $arr,
                    $i,
                    $email,
                    $context
                );
                $count = $count + 1;
                $i++;
            }
        }
    }
    if ( $report ) {
        $dashboard .= $content . '</tbody></table>';
    } else {
        $dashboard .= '</tbody></table><p>' . esc_html__( 'No payments yet.', 'quick-paypal-payments' ) . '</p>';
    }
    $coups = '';
    for ($i = 1; $i <= $coupon['couponnumber']; $i++) {
        if ( isset( $coupon['qty' . $i] ) && !empty( $coupon['code' . $i] ) ) {
            // A use taken stores the count as an integer, and a coupon used up
            // before 6.1.0 kept an empty count marked expired (QPP-89).
            if ( !empty( $coupon['expired' . $i] ) || '0' === (string) $coupon['qty' . $i] ) {
                $coups .= '<p>' . esc_html( $coupon['code' . $i] ) . ' - expired</p>';
            } elseif ( $coupon['qty' . $i] === '' ) {
                $coups .= '<p>' . esc_html( $coupon['code' . $i] ) . ' - unlimited</p>';
            } else {
                $qpp_held_note = '';
                $coups .= '<p>' . esc_html( $coupon['code' . $i] . ' - ' . $coupon['qty' . $i] ) . (( '' !== $qpp_held_note ? ' (' . $qpp_held_note . ')' : '' )) . '</p>';
            }
        }
    }
    if ( $coups && !$public ) {
        $dashboard .= '<h2>' . esc_html__( 'Coupons remaining', 'quick-paypal-payments' ) . '</h2>' . $coups;
    }
    $dashboard .= '</div></div>';
    return $dashboard;
}

function qpp_messagecontent(
    $id,
    $value,
    $options,
    $c,
    $messageoptions,
    $address,
    $arr,
    $i,
    $email,
    $context = 'admin'
) {
    global $quick_paypal_payments_fs;
    $qpp_setup = qpp_get_stored_setup();
    $qpp_ipn = qpp_get_stored_ipn();
    if ( $value['field18'] == 'Paid' && $messageoptions['hidepaid'] ) {
        return;
    }
    $public = 'public' === $context;
    $content = '<tr>';
    if ( !$email && !$public ) {
        $content .= '<td><input type="checkbox" name="' . absint( $i ) . '" value="checked" /></td>';
    }
    // get wp date format and time from options
    $format = apply_filters( 'qpp_message_date_format', 'd M y H:i' );
    $content .= '<td>' . wp_strip_all_tags( qpp_wp_date( $format, $value['field0'] ) ) . '</td>';
    foreach ( explode( ',', $options['sort'] ) as $name ) {
        $title = '';
        /*
         * Stored as a plain number, so 37.50 comes back as 37.5 and the list read
         * like a price nobody would write. Formatted to whatever the currency
         * uses, which is none for the yen and the forint.
         */
        $amount = preg_replace( '/[^.0-9]/', '', str_replace( ',', '.', (string) $value['field3'] ) );
        $amount = ( is_numeric( $amount ) ? number_format(
            (float) $amount,
            qpp_paypal_decimals( qpp_get_element( $c, 'code', '' ) ),
            '.',
            ''
        ) : $value['field3'] );
        switch ( $name ) {
            case 'field1':
                // A form with several products stores one "name x quantity" line per item.
                $content .= '<td>' . implode( '<br />', array_map( 'esc_html', qpp_reference_lines( $value['field1'] ) ) ) . '</td>';
                break;
            case 'field2':
                if ( !$options['use_multiples'] ) {
                    $content .= '<td>' . esc_html( $value['field2'] ) . '</td>';
                }
                break;
            case 'field3':
                $content .= '<td class="qpp-amount">' . esc_html( $c['b'] . $amount . $c['a'] ) . '</td>';
                break;
            case 'field4':
                if ( $options['use_stock'] ) {
                    if ( $options['stocklabel'] == $value['field4'] ) {
                        $value['field4'] = '';
                    }
                    $content .= '<td>' . esc_html( $value['field4'] ) . '</td>';
                }
                break;
            case 'field5':
                if ( $options['use_options'] ) {
                    if ( $options['optionlabel'] == $value['field5'] ) {
                        $value['field5'] = '';
                    }
                    $content .= '<td>' . esc_html( $value['field5'] ) . '</td>';
                }
                break;
            case 'field6':
                break;
            case 'field8':
                if ( !$public && ($options['useemail'] || $address['email']) ) {
                    // Older stored orders predate some fields, so read defensively.
                    $buyer_email = qpp_get_element( $value, 'field8' );
                    if ( $options['emailblurb'] == $buyer_email ) {
                        $buyer_email = '';
                    }
                    $content .= '<td>' . esc_html( $buyer_email ) . '</td>';
                }
                break;
            case 'field17':
                if ( $options['use_message'] ) {
                    if ( $options['messagelabel'] == $value['field19'] ) {
                        $value['field19'] = '';
                    }
                    $content .= '<td>' . esc_html( $value['field19'] ) . '</td>';
                }
                break;
            case 'field18':
                break;
            case 'field21':
                if ( $options['use_cf'] ) {
                    if ( $options['cflabel'] == $value['field21'] ) {
                        $value['field21'] = '';
                    }
                    $content .= '<td>' . esc_html( $value['field21'] ) . '</td>';
                }
                break;
            case 'field22':
                if ( $options['use_consent'] ) {
                    if ( $options['consentlabel'] == $value['field22'] ) {
                        $value['field22'] = '';
                    }
                    $content .= '<td>' . esc_html( $value['field22'] ) . '</td>';
                }
                break;
        }
    }
    if ( $messageoptions['showaddress'] && !$public ) {
        $arr = array(
            'field9',
            'field10',
            'field11',
            'field12',
            'field13',
            'field14',
            'field15',
            'field16',
            'field17'
        );
        foreach ( $arr as $item ) {
            if ( qpp_get_element( $value, $item ) == qpp_get_element( $address, $item ) ) {
                $value[$item] = '';
            }
            $content .= '<td>' . esc_html( $value[$item] ) . '</td>';
        }
    }
    // No status column on the public report. See qpp_messagetable().
    if ( 'public' !== $context && !$qpp_ipn['ipn'] ) {
        $status = qpp_payment_status_without_ipn( $value, $context );
        $content .= '<td><span class="' . esc_attr( $status['class'] ) . '">' . esc_html( $status['label'] ) . '</span></td>';
    } elseif ( 'public' !== $context ) {
        if ( $value['field18'] == 'Paid' ) {
            $content .= '<td class="qpp-paid">' . esc_html( $qpp_ipn['paid'] ) . '</td>';
        } elseif ( $qpp_setup['sandbox'] ) {
            /*
             * The order token, deliberately shown in sandbox so an IPN can be
             * posted by hand while testing. Labelled and set in a monospace face
             * so it reads as a reference to copy rather than a stray string.
             */
            $content .= '<td><span class="qpp-pending">' . esc_html__( 'Pending', 'quick-paypal-payments' ) . '</span>' . '<br /><code class="qpp-token" title="' . esc_attr__( 'Order token, for posting a test IPN', 'quick-paypal-payments' ) . '">' . esc_html( $value['field18'] ) . '</code></td>';
        } else {
            $content .= '<td><span class="qpp-pending">' . esc_html__( 'Pending', 'quick-paypal-payments' ) . '</span></td>';
        }
    }
    $content .= '</tr>';
    return $content;
}

function qpp_ipn() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended --  IPN has own callback security
    if ( !isset( $_REQUEST['qpp_ipn'] ) ) {
        return;
    }
    /*
     * IPN became a Silver feature in 6.0. Gated here rather than at the
     * add_action() call because template_redirect fires long after Freemius has
     * initialised, so there is no load order dependency on the global.
     */
    /** @var \Freemius $quick_paypal_payments_fs Freemius global object. */
    global $quick_paypal_payments_fs;
}

function qpp_send_confirmation(  $values, $form  ) {
    global $quick_paypal_payments_fs;
    $qpp_setup = qpp_get_stored_setup();
    $qpp = qpp_get_stored_options( $form );
    $address = qpp_get_stored_address( $form );
    $send = qpp_get_stored_send( $form );
    $auto = qpp_get_stored_autoresponder( $form );
    $currency = qpp_get_stored_curr();
    $currency = qpp_ensure_currency( $currency, $form );
    $curr = $currency[$form];
    $c = qpp_currency( $form );
    /*
     * $values reaches here from three callers that each build it their own
     * way: the form on submission, the IPN listener and Stripe. Nothing
     * enforces a shape, and this function reads a dozen keys without
     * checking, so a caller that leaves one out warned in the middle of
     * sending a customer their receipt. An order row carries the canonical
     * key list, so an empty one supplies the defaults.
     */
    $values = array_merge( qpp_order_row_to_values( array() ), ( is_array( $values ) ? $values : array() ) );
    $auto['fromname'] = ( qpp_get_element( $auto, 'fromname', false ) ? $auto['fromname'] : get_bloginfo( 'name' ) );
    $auto['fromemail'] = ( qpp_get_element( $auto, 'fromemail', false ) ? $auto['fromemail'] : get_bloginfo( 'admin_email' ) );
    // One header line each, whatever was stored.
    $auto['fromname'] = str_replace( array(
        "\r",
        "\n",
        '<',
        '>',
        '"'
    ), '', wp_specialchars_decode( (string) $auto['fromname'], ENT_QUOTES ) );
    $auto['fromemail'] = sanitize_email( $auto['fromemail'] );
    $confirmemail = ( qpp_get_element( $send, 'confirmemail', false ) ? $send['confirmemail'] : get_bloginfo( 'admin_email' ) );
    $fullamount = $c['b'] . $values['amount'] . $c['a'];
    $headers = "From: {$auto['fromname']} <{$auto['fromemail']}>\r\n" . "Content-Type: text/html; charset=\"utf-8\"\r\n";
    $subject = $auto['subject'];
    $ref = $qpp['inputreference'];
    $amt = ( $qpp['shortcodeamount'] && $qpp['fixedamount'] ? $qpp['shortcodeamount'] : $qpp['totalsblurb'] . ' ' );
    $rcolon = ( strpos( $ref, ':' ) ? '' : ': ' );
    $acolon = ( strpos( $amt, ':' ) ? '' : ': ' );
    $details = '<h2>' . esc_html__( 'Order Details:', 'quick-paypal-payments' ) . '</h2>';
    $qpp_multiples = false;
    if ( !$qpp_multiples ) {
        $details .= '<p>' . $ref . $rcolon . esc_html( $values['reference'] ) . '</p>
        <p>' . $qpp['quantitylabel'] . ': ' . esc_html( $values['quantity'] );
        if ( $values['quantity'] > 1 ) {
            $details .= ' @ ' . $c['b'] . esc_html( $values['amount'] ) . $c['a'] . ' each';
        }
        $details .= '</p>';
    }
    if ( $qpp['use_stock'] ) {
        if ( $qpp['fixedstock'] ) {
            $details .= '<p>' . $qpp['stocklabel'] . '</p>';
        } else {
            $details .= '<p>' . $qpp['stocklabel'] . ': ' . wp_strip_all_tags( $values['stock'] ) . '</p>';
        }
    }
    if ( $qpp['use_cf'] ) {
        $details .= '<p>' . $qpp['cflabel'] . ': ' . wp_strip_all_tags( $values['cf'] ) . '</p>';
    }
    if ( $qpp['use_options'] ) {
        $details .= '<p>' . $qpp['optionlabel'] . ': ' . wp_strip_all_tags( $values['option1'] ) . '</p>';
    }
    $details .= '<p>' . $amt . $acolon . $fullamount . '</p>';
    if ( $qpp['use_message'] && $qpp['messagelabel'] != $values['yourmessage'] ) {
        $details .= '<p>' . $qpp['messagelabel'] . ': ' . wp_strip_all_tags( $values['yourmessage'] ) . '</p>';
    }
    if ( isset( $send['confirmmessage'] ) && $send['confirmmessage'] ) {
        $subject = esc_html__( 'Payment Notification', 'quick-paypal-payments' );
        $contentb = '';
        if ( $qpp['useaddress'] ) {
            $contentb .= '<h2>' . esc_html__( 'Personal Details', 'quick-paypal-payments' ) . '</h2>
            <table>
            <tr><td>' . $address['email'] . '</td><td>' . esc_html( $values['email'] ) . '</td></tr></tr>
            <tr><td>' . $address['firstname'] . '</td><td>' . esc_html( $values['firstname'] ) . '</td></tr>
            <tr><td>' . $address['lastname'] . '</td><td>' . esc_html( $values['lastname'] ) . '</td></tr>
            <tr><td>' . $address['address1'] . '</td><td>' . esc_html( $values['address1'] ) . '</td></tr>
            <tr><td>' . $address['address2'] . '</td><td>' . esc_html( $values['address2'] ) . '</td></tr>
            <tr><td>' . $address['city'] . '</td><td>' . esc_html( $values['city'] ) . '</td></tr>
            <tr><td>' . $address['state'] . '</td><td>' . esc_html( $values['state'] ) . '</td></tr>
            <tr><td>' . $address['zip'] . '</td><td>' . esc_html( $values['zip'] ) . '</td></tr>
            <tr><td>' . $address['country'] . '</td><td>' . esc_html( $values['country'] ) . '</td></tr>
            <tr><td>' . $address['night_phone_b'] . '</td><td>' . esc_html( $values['night_phone_b'] ) . '</td></tr>
            </table>';
        }
        $content = '<html>' . $details . $contentb . '</html>';
        qpp_wp_mail(
            'Confirm Email',
            $confirmemail,
            $subject,
            $content,
            $headers
        );
    }
}

function qpp_total_amount(  $currency, $qpp, $values  ) {
    global $quick_paypal_payments_fs;
    $check = qpp_format_amount( $currency, $qpp, $values['amount'] );
    $quantity = ( $values['quantity'] < 1 ? '1' : wp_strip_all_tags( $values['quantity'] ) );
    $packing = 0;
    $amounttopay = $check * $quantity + $packing;
    return $amounttopay;
}

/**
 * A buyer's email address if it is exactly one valid address, otherwise ''.
 *
 * @param mixed $email The address as given.
 *
 * @return string
 */
function qpp_valid_buyer_email(  $email  ) {
    if ( !is_string( $email ) ) {
        return '';
    }
    $email = trim( $email );
    if ( '' === $email || preg_match( '/[\\s,;<>]/', $email ) || !is_email( $email ) || sanitize_email( $email ) !== $email ) {
        return '';
    }
    return $email;
}

function qpp_start_transaction(
    &$paypal,
    $currency,
    $qpp,
    $v,
    $form,
    $payment
) {
    global $quick_paypal_payments_fs;
    /*
    	Use GET Variables
    */
    $amount = (float) $payment->totalamount;
    $name = (string) $payment->items[0]['item_name'];
    $qty = (float) $payment->items[0]['quantity'];
    $order = $paypal->NewOrder();
    $items = array();
    foreach ( $payment->items as $k => $i ) {
        $item = $order->NewItem( $i['amount'], $i['quantity'] );
        /*
        	Build Item Name
        */
        $option = '';
        if ( isset( $v['option1'] ) ) {
            $option = ' (' . $v['option1'] . ')';
        }
        $item->setAttribute( 'NAME', $i['item_name'] . $option );
        $items[] = $item;
    }
    /*
    	Build Note
    */
    if ( isset( $v['yourmessage'] ) && strlen( $v['yourmessage'] ) ) {
        $order->setAttribute( 'NOTETEXT', $v['yourmessage'] );
    }
    /*
    	Build Address
    */
    $a_vars = array(
        'firstname'     => 'CALCULATE',
        'lastname'      => 'CALCULATE',
        'address1'      => 'SHIPTOSTREET',
        'address2'      => 'SHIPTOSTREET',
        'city'          => 'SHIPTOCITY',
        'state'         => 'SHIPTOSTATE',
        'zip'           => 'SHIPTOZIP',
        'country'       => 'SHIPTOCOUNTRY',
        'night_phone_b' => 'SHIPTOPHONENUM',
    );
    $name = $fname = $lname = '';
    foreach ( $payment->address as $k => $val ) {
        if ( array_key_exists( $k, $a_vars ) ) {
            $prop = $a_vars[$k];
            // Address variable -- COLLECT IT
            switch ( $prop ) {
                case 'CALCULATE':
                    if ( $k == 'firstname' ) {
                        $fname = $val;
                    } else {
                        $lname = $val;
                    }
                    break;
                default:
                    $order->setAttribute( $prop, $val );
                    break;
            }
        }
    }
    if ( !empty( $fname ) || !empty( $lname ) ) {
        $name = trim( $fname . ' ' . $lname );
        $order->setAttribute( 'SHIPTONAME', $name );
    }
    if ( $v['coupon'] ) {
        $x = $order->dump();
        $x = $x['PAYMENTREQUEST_0_ITEMAMT'];
        // Apply coupon
        $discount = $v['coupon']['value'];
        if ( $v['coupon']['type'] == 'percent' ) {
            $discount = $x * ($discount * 0.01);
        }
        if ( $discount > $x ) {
            $discount = $x;
        }
        // Add the discount
        $item = $order->NewItem( -1 * abs( $discount ), 1 );
        $item->setAttribute( 'NAME', __( 'Coupon Code:', 'quick-paypal-payments' ) . ' ' . $v['coupon']['code'] );
    }
    /*
    	Handle Shipping & Handling
    */
    $postage = 0;
    $processing = 0;
    /*
    	Add IPN code and put this transaction into the MESSAGES table
    */
    $ipn = qpp_get_stored_ipn();
    if ( isset( $ipn['ipn'] ) && $ipn['ipn'] == 'checked' ) {
        $ipn_url = ( $ipn['listener'] ? $ipn['listener'] : $ipn['default'] );
        global $qpp_current_custom;
        $order->setAttribute( 'CUSTOM', $payment->custom );
        $order->setAttribute( 'NOTIFYURL', $ipn_url );
    }
    /*
    	Add currency code
    	Defaults to USD
    */
    if ( !empty( $currency ) ) {
        $order->setAttribute( 'CURRENCYCODE', $currency );
    }
}

function qpp_execute_transaction(  $p  ) {
    return $p->execute();
}

function qpp_nice_label(
    $id,
    $name,
    $type,
    $label,
    $labelType,
    $error,
    $value
) {
    global $quick_paypal_payments_fs;
    /*
     * Values can come from the visitor, through the ?reference= and ?coupon=
     * prefill link or a resubmitted form, so they are escaped here. A quote in
     * ?coupon= used to add a style attribute to the input (QPP-60). Labels are
     * the merchant's own settings and may carry markup, so they are left to
     * the wp_kses() the whole form goes through.
     */
    $class = '';
    if ( $type == 'text' ) {
        $v = ( $value == $label ? '' : $value );
        switch ( $labelType ) {
            case 0:
                $returning = '<div class="qpp_nice_label qpp_label_none">';
                $returning .= '<input type="text" id="' . esc_attr( $id ) . '"' . $class . ' name="' . esc_attr( $name ) . '" value="' . qpp_esc_visitor_attr( $v ) . '" ' . $error . ' />';
                break;
            case 1:
                $returning = '<div class="qpp_nice_label qpp_label_tiny">';
                $returning .= '<label for="' . esc_attr( $id ) . '">' . $label . '</label>';
                $returning .= '<input type="text" id="' . esc_attr( $id ) . '"' . $class . ' name="' . esc_attr( $name ) . '" value="' . qpp_esc_visitor_attr( $v ) . '" ' . $error . ' />';
                break;
            case 2:
                $returning = '<div class="qpp_nice_label qpp_label_blur">';
                $returning .= '<input type="text" id="' . esc_attr( $id ) . '"' . $class . ' name="' . esc_attr( $name ) . '"  ' . $error . ' value="' . qpp_esc_visitor_attr( $v ) . '" placeholder="' . qpp_esc_visitor_attr( $value ) . '" />';
                break;
            case 3:
                $returning = '<div class="qpp_nice_label qpp_label_line">';
                $returning .= '<label for="' . esc_attr( $id ) . '">' . $label . '</label>';
                $returning .= '<input type="text" id="' . esc_attr( $id ) . '"' . $class . ' name="' . esc_attr( $name ) . '" value="' . qpp_esc_visitor_attr( $v ) . '" ' . $error . ' />';
                break;
        }
    } elseif ( $type == 'textarea' ) {
        // textarea
        switch ( $labelType ) {
            case 0:
                $v = ( $value == $label ? '' : $value );
                $returning = '<div class="qpp_nice_label qpp_label_none">';
                $returning .= '<textarea rows="4" label="message" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $error . '>' . qpp_inert_shortcodes( esc_textarea( stripslashes( $v ) ) ) . '</textarea>';
                break;
            case 1:
                $v = ( $value == $label ? '' : $value );
                $returning = '<div class="qpp_nice_label qpp_label_tiny">';
                $returning .= '<label for="' . esc_attr( $id ) . '">' . $label . '</label>';
                $returning .= '<textarea rows="4" label="message" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $error . '>' . qpp_inert_shortcodes( esc_textarea( stripslashes( $v ) ) ) . '</textarea>';
                break;
            case 2:
                $returning = '<div class="qpp_nice_label qpp_label_blur">';
                $returning .= '<textarea rows="4" label="message" name="' . esc_attr( $name ) . '"' . $error . ' placeholder="' . esc_attr( $value ) . '" /></textarea>';
                break;
            case 3:
                $v = ( $value == $label ? '' : $value );
                $returning = '<div class="qpp_nice_label qpp_label_line">';
                $returning .= '<label for="' . esc_attr( $id ) . '">' . $label . '</label>';
                $returning .= '<textarea rows="4" label="message" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $error . '>' . qpp_inert_shortcodes( esc_textarea( stripslashes( $v ) ) ) . '</textarea>';
                break;
        }
    }
    $returning .= '</div>';
    return $returning;
}

function qpp_get_element(  $array, $key, $default = ''  ) {
    if ( !is_array( $array ) ) {
        return $array;
    }
    if ( array_key_exists( $key, $array ) ) {
        return $array[$key];
    }
    return $default;
}

/**
 * legacy code licence validation
 *
 * @return bool|mixed
 */
function qpp_is_platinum() {
    global $quick_paypal_payments_fs;
    if ( $quick_paypal_payments_fs->can_use_premium_code() && $quick_paypal_payments_fs->is_plan( 'platinum' ) ) {
        return true;
    }
    $qpp_key = get_option( 'qpp_key', array(
        'authorised' => false,
    ) );
    return $qpp_key['authorised'];
}

function qpp_wp_mail(
    $type,
    $qpp_email,
    $title,
    $content,
    $headers
) {
    add_action(
        'wp_mail_failed',
        function ( $wp_error ) {
            /**  @var $wp_error \WP_Error */
            if ( defined( 'WP_DEBUG' ) && true == WP_DEBUG && is_wp_error( $wp_error ) ) {
                trigger_error( 'QPP Email - wp_mail error msg : ' . esc_html( $wp_error->get_error_message() ), E_USER_WARNING );
            }
        },
        10,
        1
    );
    if ( defined( 'WP_DEBUG' ) && true == WP_DEBUG ) {
        trigger_error( 'QPP Email message about to send: ' . esc_html( $type ), E_USER_NOTICE );
    }
    $decode_title = html_entity_decode( $title, ENT_QUOTES );
    $headers .= "X-Entity-Ref-ID: " . uniqid() . "\r\n";
    $headers = apply_filters(
        'qpp_email_headers',
        $headers,
        $type,
        $qpp_email,
        $title,
        $content,
        $headers
    );
    $decode_title = apply_filters(
        'qpp_email_title',
        $decode_title,
        $type,
        $qpp_email,
        $title,
        $content,
        $headers
    );
    $qpp_email = apply_filters(
        'qpp_email_to',
        $qpp_email,
        $type,
        $qpp_email,
        $title,
        $content,
        $headers
    );
    $res = wp_mail(
        $qpp_email,
        $decode_title,
        $content,
        $headers
    );
    if ( defined( 'WP_DEBUG' ) && true == WP_DEBUG ) {
        if ( true === $res ) {
            trigger_error( 'QPP Email - wp_mail responded OK : ' . esc_html( $type ), E_USER_NOTICE );
        } else {
            trigger_error( 'QPP Email - wp_mail responded FAILED to send : ' . esc_html( $type ), E_USER_WARNING );
        }
    }
}

function qpp_wp_date(  $format, $date  ) {
    // check if date is not a epoch int timestamp but a string
    if ( !is_numeric( $date ) ) {
        return $date;
    }
    return wp_date( $format, $date );
}
