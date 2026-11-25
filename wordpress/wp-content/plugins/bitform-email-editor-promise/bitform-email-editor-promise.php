<?php
/**
 * Plugin Name: Bit Form Email Editor Promise
 * Description: Keeps WordPress TinyMCE on the native Promise while that script evaluates on Bit Form screens, so the email template editor does not crash after Bluebird has replaced window.Promise.
 * Version: 1.0.1
 * Author: Cafe Marg
 *
 * @package CafeMarg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bit Form admin screen (admin.php?page=bitform).
 */
function cafe_marg_is_bitform_admin_screen() {
	if ( ! is_admin() || ! isset( $_GET['page'] ) ) {
		return false;
	}

	$page = wp_unslash( $_GET['page'] );
	if ( ! is_string( $page ) ) {
		return false;
	}

	return 'bitform' === sanitize_key( $page );
}

/**
 * Save the native Promise before any other plugin output in the admin head.
 *
 * admin-header.php prints its own inline script first (it does not touch
 * Promise), then fires admin_enqueue_scripts. Priority PHP_INT_MIN runs before
 * other callbacks on that hook, and before admin_print_scripts-{$hook} and the
 * enqueued head scripts. Bluebird's browser build replaces window.Promise as
 * soon as it loads, so this has to run first.
 */
function cafe_marg_capture_native_promise() {
	static $printed = false;

	if ( $printed || ! cafe_marg_is_bitform_admin_screen() ) {
		return;
	}

	$printed = true;

	echo "<script id=\"cafe-marg-native-promise\">if(!window.__cafeMargNativePromise){window.__cafeMargNativePromise=window.Promise;}</script>\n";
}
add_action( 'admin_enqueue_scripts', 'cafe_marg_capture_native_promise', PHP_INT_MIN );

/**
 * JavaScript that runs immediately before wp-tinymce.php.
 *
 * TinyMCE snapshots window.Promise while that file evaluates
 * (`de = window.Promise ? window.Promise : polyfill`, then `util.Promise = de`).
 * The email editor later calls `new tinymce.util.Promise`. If the snapshot is
 * Bluebird, Bit Form's core-js polyfill rewrites it and Bluebird throws
 * "the promise constructor cannot be invoked directly".
 */
function cafe_marg_promise_before_js() {
	return <<<'JS'
(function () {
  var nativePromise = window.__cafeMargNativePromise;
  function isNative(ctor) {
    return typeof ctor === "function" && Function.prototype.toString.call(ctor).indexOf("[native code]") !== -1;
  }
  if (!isNative(nativePromise) || window.Promise === nativePromise) {
    return;
  }
  window.__cafeMargPromiseBeforeTinymce = window.Promise;
  window.Promise = nativePromise;
})();
JS;
}

/**
 * Put back whatever constructor was current before the TinyMCE tag.
 */
function cafe_marg_promise_after_js() {
	return <<<'JS'
(function () {
  if (typeof window.__cafeMargPromiseBeforeTinymce === "function") {
    window.Promise = window.__cafeMargPromiseBeforeTinymce;
  }
})();
JS;
}

/**
 * Attach the swap to the TinyMCE handle so WordPress prints it as
 * before-inline, script src, after-inline. Inline scripts also stop core from
 * folding this handle into load-scripts.php, which would drop a per-tag wrap.
 *
 * admin_print_scripts priority 0 is after Bit Form enqueues tinymce_js and
 * before print_head_scripts (priority 20) or the footer queue.
 */
function cafe_marg_bracket_tinymce_promise() {
	static $added = false;

	if ( $added || ! cafe_marg_is_bitform_admin_screen() ) {
		return;
	}

	if ( ! wp_script_is( 'tinymce_js', 'registered' ) ) {
		return;
	}

	$added = true;
	wp_add_inline_script( 'tinymce_js', cafe_marg_promise_before_js(), 'before' );
	wp_add_inline_script( 'tinymce_js', cafe_marg_promise_after_js(), 'after' );
}
add_action( 'admin_print_scripts', 'cafe_marg_bracket_tinymce_promise', 0 );

/**
 * Keep the TinyMCE src parser-blocking between the two inline scripts.
 *
 * async, defer, and type=module all run the file after the following inline
 * script, so the restore would put Bluebird back before TinyMCE took its snapshot.
 *
 * @param string $tag    Script tag HTML.
 * @param string $handle Script handle.
 * @param string $src    Script URL.
 * @return string
 */
function cafe_marg_tinymce_script_blocking( $tag, $handle, $src ) {
	if ( 'tinymce_js' !== $handle || ! cafe_marg_is_bitform_admin_screen() ) {
		return $tag;
	}

	if ( ! is_string( $src ) || false === strpos( $src, 'wp-tinymce.php' ) ) {
		return $tag;
	}

	$updated = preg_replace_callback(
		'#<script\b[^>]*\bsrc=(["\'])[^"\']*wp-tinymce\.php[^"\']*\1[^>]*>#i',
		static function ( $matches ) {
			$open = preg_replace( '/\s(?:async|defer)(?:=(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/i', '', $matches[0] );
			$open = preg_replace( '/\stype=(?:"module"|\'module\'|module)(?=[\s>])/i', '', $open );
			return $open;
		},
		$tag
	);

	return is_string( $updated ) ? $updated : $tag;
}
add_filter( 'script_loader_tag', 'cafe_marg_tinymce_script_blocking', PHP_INT_MAX, 3 );
