<?php
$GLOBALS['bf_out'] = array();
$GLOBALS['bf_dirs'] = array( 'boldform', 'boldform-lite', 'boldform-pro' );

// Resolve the file a callback is defined in — the only reliable way to attribute
// a closure to a plugin. Signature matching fails: composed closures live in
// core.php / extended.php, whose names contain no product token.
$GLOBALS['bf_file_of'] = function ( $fn ) {
	try {
		if ( is_array( $fn ) ) {
			$r = new ReflectionMethod( is_object( $fn[0] ) ? get_class( $fn[0] ) : $fn[0], $fn[1] );
		} elseif ( is_string( $fn ) && function_exists( $fn ) ) {
			$r = new ReflectionFunction( $fn );
		} elseif ( $fn instanceof Closure ) {
			$r = new ReflectionFunction( $fn );
		} elseif ( is_object( $fn ) && method_exists( $fn, '__invoke' ) ) {
			$r = new ReflectionMethod( $fn, '__invoke' );
		} else { return ''; }
		return (string) $r->getFileName();
	} catch ( Throwable $e ) { return ''; }
};

$file_of = $GLOBALS['bf_file_of'];
$is_bf = function ( $file ) {
	if ( '' === $file ) { return false; }
	return (bool) preg_match( '#/plugins/(boldform|boldform-lite|boldform-pro)/#', $file );
};

$hooks = array();
foreach ( $GLOBALS['wp_filter'] as $name => $obj ) {
	$n = 0;
	$src = array();
	foreach ( $obj->callbacks as $prio => $cbs ) {
		foreach ( $cbs as $cb ) {
			$file = $file_of( $cb['function'] );
			if ( $is_bf( $file ) ) {
				$n++;
				// Record WHERE each callback comes from. Attributing a difference by
				// hook NAME is unreliable: Appsero builds its hook names at runtime
				// ($slug . '_tracker_send_event'), so a name-based allowlist misses them.
				$src[] = preg_replace( '#^.*/plugins/[^/]+/#', '', $file );
			}
		}
	}
	if ( $n ) { $hooks[ $name ] = array_values( array_unique( $src ) ); }
}
ksort( $hooks );
$GLOBALS['bf_out']['hooks'] = $hooks;

foreach ( array( 'boldform_builder_fields', 'boldform_field_library', 'boldform_builder_field_groups', 'boldform_allowed_field_types', 'boldform_skip_field_types' ) as $f ) {
	$v = apply_filters( $f, array() );
	$out = array();
	if ( is_array( $v ) ) {
		foreach ( $v as $k => $item ) {
			if ( is_array( $item ) && isset( $item['type'] ) ) { $out[] = $item['type']; }
			elseif ( is_array( $item ) && isset( $item['key'] ) ) { $out[] = $item['key']; }
			elseif ( is_string( $k ) ) { $out[] = $k; }
			elseif ( is_string( $item ) ) { $out[] = $item; }
		}
	}
	$out = array_values( array_unique( $out ) ); sort( $out );
	$GLOBALS['bf_out'][ $f ] = $out;
	// Who is registered on it, and from where.
	$who = array();
	if ( isset( $GLOBALS['wp_filter'][ $f ] ) ) {
		foreach ( $GLOBALS['wp_filter'][ $f ]->callbacks as $prio => $cbs ) {
			foreach ( $cbs as $cb ) { $who[] = $prio . ':' . str_replace( ABSPATH, '', $file_of( $cb['function'] ) ); }
		}
	}
	$GLOBALS['bf_out'][ $f . '__callbacks' ] = $who;
}

// Module enablement, as the gate actually evaluates it.
$states = array();
foreach ( array( 'boldform_ext', 'boldform_pro' ) as $fn ) {
	if ( function_exists( $fn ) ) {
		$i = $fn();
		if ( is_object( $i ) && method_exists( $i, 'get_feature_modules' ) ) {
			foreach ( array_keys( $i->get_feature_modules() ) as $m ) {
				$states[ $m ] = method_exists( $i, 'is_module_enabled' ) ? ( $i->is_module_enabled( $m ) ? 'on' : 'OFF' ) : '?';
			}
		}
	}
}
ksort( $states );
$GLOBALS['bf_out']['module_states'] = $states;

file_put_contents( getenv( 'BF_PROBE_OUT' ), wp_json_encode( $GLOBALS['bf_out'], JSON_PRETTY_PRINT ) );
echo "hooks=" . count( $GLOBALS['bf_out']['hooks'] )
   . " builder_fields=" . count( $GLOBALS['bf_out']['boldform_builder_fields'] )
   . " field_library=" . count( $GLOBALS['bf_out']['boldform_field_library'] )
   . " modules_on=" . count( array_filter( $states, function ( $v ) { return 'on' === $v; } ) ) . "/" . count( $states ) . "\n";
