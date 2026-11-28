<?php
/**
 * Reading a number out of a free-text settings field.
 *
 * Shared by both builds. Free of side effects at load so the unit bootstrap can
 * require it. It used to live in accounts.php, which is now premium only.
 *
 * @package Quick_Paypal_Payments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads a number out of a settings field a merchant typed into.
 *
 * The fields are free text, so they arrive with currency symbols, spaces, a
 * comma for a decimal point, or nothing at all. The old check was
 * is_numeric( (float) $value ), which is true for everything, because casting to
 * float is what it was meant to be guarding against: an empty postage
 * percentage got through it and "" / 100 is a TypeError in PHP 8, so a form with
 * postage switched on and no percentage entered fatally errored on submission.
 *
 * @param mixed $value Stored setting.
 *
 * @return float|null The number, or null if there is not one.
 */
function qpp_numeric_setting( $value ) {
	if ( is_int( $value ) || is_float( $value ) ) {
		return (float) $value;
	}

	// A comma is a decimal point to most of Europe, and "2,50" cast straight to
	// float is 2.0, which silently undercharges rather than failing.
	$clean = str_replace( ',', '.', (string) $value );
	$clean = preg_replace( '/[^.0-9-]/', '', $clean );

	if ( ! is_numeric( $clean ) ) {
		return null;
	}

	return (float) $clean;
}
