<?php
/** Exact GetMCP 1.9 package and adapter compatibility contract. */
declare( strict_types=1 );

define( 'GETMCP_EXTENSIONS_PATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
require_once GETMCP_EXTENSIONS_PATH . 'includes/class-runtime.php';

$vendor = getenv( 'GETMCP_190_VENDOR_ROOT' );
if ( ! $vendor || ! is_dir( $vendor ) ) {
	fwrite( STDERR, "Set GETMCP_190_VENDOR_ROOT to an isolated reviewed GetMCP 1.9.0 package.\n" );
	exit( 2 );
}
$vendor = rtrim( $vendor, '/\\' ) . DIRECTORY_SEPARATOR;
$checks = 0;
$assert = static function ( bool $ok, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $ok ) { throw new RuntimeException( $message ); }
};
$profile = \GetMCPExtensions\Runtime::inspect( $vendor );
$assert( 'vendor-original-1.9.0' === $profile['profile'], 'The exact reviewed 1.9.0 build must be recognized.' );
$assert( array() === $profile['errors'], 'The reviewed package must not report compatibility errors.' );
$assert( 'compat/versions/1.9.0/includes/execution/class-tool-executor.php' === ( $profile['classes']['GetMCP\\Execution\\ToolExecutor'] ?? null ), 'The 1.9 tool executor must use its separately reviewed adapter.' );
$assert( 'compat/versions/1.9.0/includes/protocol/class-json-rpc-router.php' === ( $profile['classes']['GetMCP\\Protocol\\JsonRpcRouter'] ?? null ), 'Legacy endpoints must use a separately reviewed 1.9 router.' );

$manifest = json_decode( file_get_contents( GETMCP_EXTENSIONS_PATH . 'compatibility.json' ), true, 512, JSON_THROW_ON_ERROR );
$files = $manifest['profiles']['vendor-original-1.9.0'];
$temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'getmcp-190-contract-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $temp, 0700, true ) ) { throw new RuntimeException( 'Could not create the isolated fixture.' ); }
try {
	foreach ( array_keys( $files ) as $file ) {
		$target = $temp . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $file );
		if ( ! is_dir( dirname( $target ) ) && ! mkdir( dirname( $target ), 0700, true ) ) { throw new RuntimeException( 'Could not prepare the fixture directory.' ); }
		if ( ! copy( $vendor . $file, $target ) ) { throw new RuntimeException( 'Could not prepare the fixture file.' ); }
	}
	$guarded = $temp . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth' . DIRECTORY_SEPARATOR . 'class-rate-limiter.php';
	file_put_contents( $guarded, "\n// Changed synthetic fixture.\n", FILE_APPEND );
	$altered = \GetMCPExtensions\Runtime::inspect( $temp . DIRECTORY_SEPARATOR );
	$assert( '' === $altered['profile'], 'An altered 1.9 core must remain unrecognized.' );
} finally {
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $temp, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $items as $item ) { $item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() ); }
	rmdir( $temp );
}
echo "Passed {$checks} compatibility assertions.\n";
