<?php
/**
 * Partial: checkout/partials/country-field.php — one checkout Country control
 * (label + select-or-fixed-value + error span). The caller keeps its own wrapper
 * element and class names, so core's `.tc-field` and the Marketplace's
 * `.col-12` both include this file (#819 — one partial, never a copy).
 *
 * B175 (0.2.87): `$countries` is the list the caller wants offered — normally
 * `$data['checkout_countries']` from CheckoutManager::get_checkout_data(),
 * which is the store's served countries when the cart ships and the full list
 * otherwise. With exactly ONE country the select becomes a hidden input plus a
 * static "Ships to {Country} only" line; checkout.js reads the field by id and
 * fetches shipping methods for a pre-filled country on load, so nothing else
 * changes for it (address-autocomplete.js leaves hidden inputs alone).
 *
 * @var string               $field         'billing' | 'shipping' → id/name "{field}_country".
 * @var array<string,string> $countries     code => name.
 * @var string               $selected      ISO code to pre-select ('' = none).
 * @var bool                 $required      Adds `required` to the select (billing).
 * @var string               $label_class   Class for the <label> ('' for core, 'tcm-label' Marketplace).
 * @var string               $select_class  Class for the <select> ('tc-input tc-select' | 'tcm-select').
 * @var string               $error_class   Class for the error <span> ('tc-field__error' | 'tcm-field__error tc-field__error').
 * @var string               $star_class    Class for the required star <span> ('' | 'tcm-u-text-accent').
 * @since 0.2.87
 */
defined( 'ABSPATH' ) || exit;

$_tc_cf_field     = ( $field ?? 'billing' ) === 'shipping' ? 'shipping' : 'billing';
$_tc_cf_id        = $_tc_cf_field . '_country';
$_tc_cf_countries = is_array( $countries ?? null ) ? $countries : ( function_exists( 'titancart_get_countries' ) ? titancart_get_countries() : [] );
$_tc_cf_selected  = strtoupper( (string) ( $selected ?? '' ) );
$_tc_cf_required  = ! empty( $required );
$_tc_cf_label_cls = (string) ( $label_class ?? '' );
$_tc_cf_sel_cls   = (string) ( $select_class ?? 'tc-input tc-select' );
$_tc_cf_err_cls   = (string) ( $error_class ?? 'tc-field__error' );
$_tc_cf_star_cls  = (string) ( $star_class ?? '' );

if ( count( $_tc_cf_countries ) === 1 ) :
    $_tc_cf_only_code = (string) array_key_first( $_tc_cf_countries );
    $_tc_cf_only_name = (string) $_tc_cf_countries[ $_tc_cf_only_code ];
?>
    <label class="<?php echo esc_attr( $_tc_cf_label_cls ); ?>"><?php esc_html_e( 'Country', 'titancart-lite' ); ?></label>
    <input type="hidden" id="<?php echo esc_attr( $_tc_cf_id ); ?>" name="<?php echo esc_attr( $_tc_cf_id ); ?>" value="<?php echo esc_attr( $_tc_cf_only_code ); ?>" data-tc-fixed-country="1" />
    <p class="tc-field__static" id="<?php echo esc_attr( $_tc_cf_id ); ?>_static" style="margin:6px 0 0;font-size:14px;line-height:1.5;">
        <?php
        /* translators: %s: country name */
        echo esc_html( sprintf( __( 'Ships to %s only', 'titancart-lite' ), $_tc_cf_only_name ) );
        ?>
    </p>
<?php else : ?>
    <label for="<?php echo esc_attr( $_tc_cf_id ); ?>" class="<?php echo esc_attr( $_tc_cf_label_cls ); ?>"><?php esc_html_e( 'Country', 'titancart-lite' ); ?> <span class="<?php echo esc_attr( $_tc_cf_star_cls ); ?>" aria-hidden="true">*</span></label>
    <select id="<?php echo esc_attr( $_tc_cf_id ); ?>" name="<?php echo esc_attr( $_tc_cf_id ); ?>" class="<?php echo esc_attr( $_tc_cf_sel_cls ); ?>"<?php echo $_tc_cf_required ? ' required' : ''; ?>>
        <option value=""><?php esc_html_e( '— Select country —', 'titancart-lite' ); ?></option>
        <?php foreach ( $_tc_cf_countries as $_tc_cf_code => $_tc_cf_name ) : ?>
            <option value="<?php echo esc_attr( $_tc_cf_code ); ?>"<?php selected( $_tc_cf_selected, strtoupper( (string) $_tc_cf_code ) ); ?>><?php echo esc_html( $_tc_cf_name ); ?></option>
        <?php endforeach; ?>
    </select>
<?php endif; ?>
    <span class="<?php echo esc_attr( $_tc_cf_err_cls ); ?>" data-field="<?php echo esc_attr( $_tc_cf_id ); ?>"></span>
