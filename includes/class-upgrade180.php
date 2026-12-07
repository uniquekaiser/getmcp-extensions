<?php
/** Guarded, deliberately narrow 1.8.0 sign-in migration. */
namespace GetMCPExtensions;

final class Upgrade180 {
	private const ADAPTERS_180 = array(
		'\\GetMCP\\Core\\ServerManager' => array( 'compat/versions/1.8.0/includes/core/class-server-manager.php', '297a8916c6e50dd11b7eb97fa5be92464d581e33dbdcea3148f42226514659eb' ),
		'\\GetMCP\\Protocol\\JsonRpcRouter' => array( 'compat/versions/1.8.0/includes/protocol/class-json-rpc-router.php', 'aad5de890f9fb2f6ed8a0ca7c707770fd55f5a02a8712860b2ff9be92c6d24cb' ),
		'\\GetMCP\\Execution\\ToolExecutor' => array( 'compat/versions/1.8.0/includes/execution/class-tool-executor.php', '6e8e9040cd503dd522b6cc2e5b9306130db9447decd1e06971909ade1c3ad6cc' ),
		'\\GetMCP\\Protocol\\ToolsCallHandler' => array( 'compat/versions/1.8.0/includes/protocol/class-tools-call-handler.php', '1b52b00d1990efddd02b20bc23631cefe42d51b76b33d565bff1c2c8cac80390' ),
		'\\GetMCP\\Api\\ServersController' => array( 'compat/versions/1.8.0/includes/api/class-servers-controller.php', '0f79a5f1d234edb330bcc9cda6dc76522177c4089654685c1c9e3c7f6f87f7cf' ),
		'\\GetMCP\\Builtin\\BuiltinTools' => array( 'compat/versions/1.8.0/includes/builtin/class-builtin-tools.php', '1f2769370078257aa02fdbe505e942780f0557b6718413c66d04721568f9dfa8' ),
	);
	private const ADAPTERS_181_BETA = array(
		'\\GetMCP\\Api\\ServersController' => array( 'compat/versions/1.8.1-beta2/includes/api/class-servers-controller.php', '467949de9d6e06e3d3130e502546553a6469376c3769e4e451042229bd215246' ),
		'\\GetMCP\\Execution\\ToolExecutor' => array( 'compat/versions/1.8.1-beta2/includes/execution/class-tool-executor.php', '0e19203bd58832a61aca21499d7a18316832b7e37f275db88de4e350b871180d' ),
	);
    private const ADAPTERS_190 = array(
		'\\GetMCP\\Core\\ServerManager' => array( 'compat/versions/1.9.0/includes/core/class-server-manager.php', '0e9a7af5f7b7ed86a12e01fb8d8869d7dd0cfd3ee54d5c0e430f9cca5113bd24' ),
		'\\GetMCP\\Protocol\\JsonRpcRouter' => array( 'compat/versions/1.9.0/includes/protocol/class-json-rpc-router.php', 'b72e1f2858cd258166fd3530a3a3814e5b9acd1c53a0e12a826a6da754117eb8' ),
        '\\GetMCP\\Execution\\ToolExecutor' => array( 'compat/versions/1.9.0/includes/execution/class-tool-executor.php', '414b595017ffed63e43139df4977caac10970b1128f8b300c9d8997a577c7426' ),
		'\\GetMCP\\Protocol\\ToolsCallHandler' => array( 'compat/versions/1.9.0/includes/protocol/class-tools-call-handler.php', '89eb5d62e186777278170faa3f858c58a7fcac1a22c99d8b91a919c303d1e6a9' ),
		'\\GetMCP\\Api\\ServersController' => array( 'compat/versions/1.9.0/includes/api/class-servers-controller.php', '6f78413458e7bb51b2577dacf096e21e72fb8a84ce431dd8bef39f6f71118b52' ),
		'\\GetMCP\\Builtin\\BuiltinTools' => array( 'compat/versions/1.9.0/includes/builtin/class-builtin-tools.php', '66705b495e0efff40757288245f88116b3bff9a90070e0ac4efb77f37c493841' ),
		'\\GetMCP\\Gateway\\FeatureHandler' => array( 'compat/versions/1.9.0/includes/gateway/class-feature-handler.php', '36f05d5afdb8b994aa0c5580ec4780e6ab56712388acc1a23a5691a5ac4fb1d2' ),
    );

	private static function adapters( ?string $profile = null ): array {
		$profile = $profile ?? Runtime::profile();
		if ( 'vendor-original-1.8.0' === $profile ) { return self::ADAPTERS_180; }
		if ( 'vendor-original-1.8.1-beta2' === $profile ) { return array_replace( self::ADAPTERS_180, self::ADAPTERS_181_BETA ); }
        if ( 'vendor-original-1.9.0' === $profile ) { return self::ADAPTERS_190; }
		return array();
	}
    /** @wp-test feature=upgrade.180 scenario=preview-refusal */
    public static function preview( int $id ) {
        if ( ! current_user_can( 'manage_options' ) ) { return new \WP_Error( 'upgrade_forbidden', 'You cannot review this migration.', array( 'status' => 403 ) ); }
        return self::inspect( $id );
    }

    /**
     * Convert one eligible standalone sign-in, preserving the remaining row.
     * All dependent reads happen inside a serializable InnoDB transaction.
     * @wp-test feature=upgrade.180 scenario=standalone-signin
     */
    public static function migrate( int $id, string $expected ) {
        global $wpdb;
        if ( ! current_user_can( 'manage_options' ) ) { return new \WP_Error( 'upgrade_forbidden', 'You cannot run this migration.', array( 'status' => 403 ) ); }
        if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $expected ) ) { return new \WP_Error( 'upgrade_revision_required', 'Review this server before migrating it.', array( 'status' => 400 ) ); }
        if ( ! self::transactional_tables() ) { return new \WP_Error( 'upgrade_storage_unsupported', 'Migration requires transactional database tables.', array( 'status' => 409 ) ); }
        if ( false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' ) || false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new \WP_Error( 'upgrade_storage_error', 'Could not start a safe migration transaction.', array( 'status' => 500 ) );
        }
        try {
            $review = self::inspect( $id );
            if ( is_wp_error( $review ) ) { $wpdb->query( 'ROLLBACK' ); return $review; }
            if ( 'eligible' !== $review['state'] || ! hash_equals( $review['revision'], $expected ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new \WP_Error( 'upgrade_conflict', 'The server is no longer eligible or changed since review.', array( 'status' => 409 ) );
            }
            // MariaDB's ON UPDATE timestamp must not rewrite unrelated metadata.
            $current = $wpdb->get_row( $wpdb->prepare( "SELECT updated_at FROM {$wpdb->prefix}getmcp_servers WHERE id = %d", $id ), ARRAY_A );
            if ( ! is_array( $current ) || ! array_key_exists( 'updated_at', $current ) ) { throw new \RuntimeException( 'The server could not be rechecked.' ); }
            $updated = $wpdb->update( $wpdb->prefix . 'getmcp_servers', array( 'auth_type' => 'wordpress', 'updated_at' => $current['updated_at'] ), array( 'id' => $id, 'server_kind' => 'native', 'kind' => 'standard', 'auth_type' => 'oauth' ) );
            if ( 1 !== $updated ) { throw new \RuntimeException( 'The server could not be updated.' ); }
            if ( false === $wpdb->query( 'COMMIT' ) ) { throw new \RuntimeException( 'The migration could not be committed.' ); }
            wp_cache_delete( 'getmcp_server_' . $id );
            return array( 'id' => $id, 'state' => 'migrated' );
        } catch ( \Throwable $e ) {
            $wpdb->query( 'ROLLBACK' );
            return new \WP_Error( 'upgrade_failed', 'Migration could not be confirmed. Review the server again.', array( 'status' => 500 ) );
        }
    }

    private static function inspect( int $id ) {
        global $wpdb;
        if ( $id <= 0 ) { return new \WP_Error( 'upgrade_invalid_id', 'A positive server ID is required.', array( 'status' => 400 ) ); }
        $server = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}getmcp_servers WHERE id = %d", $id ), ARRAY_A );
        if ( ! is_array( $server ) ) { return new \WP_Error( 'upgrade_not_found', 'Server not found.', array( 'status' => 404 ) ); }
        $reviewed = ! is_multisite() && self::reviewed_core() && '1.35' === get_option( 'getmcp_db_version' );
        $enabled = self::option( 'getmcp_extensions_deactivated' );
        $switches = self::option( 'getmcp_extensions_settings' );
        $global_gateway = self::option( 'getmcp_gateway_enabled' );
        $store = self::option( Upgrade180Store::OPTION );
        $gateway_rows = self::exists( "SELECT (SELECT COUNT(*) FROM {$wpdb->prefix}getmcp_servers WHERE server_kind = 'gateway' OR kind = 'bundle') + (SELECT COUNT(*) FROM {$wpdb->prefix}getmcp_bundle_members)" );
        $gateway_risk = false === $global_gateway || '0' === $global_gateway || 0 === $global_gateway ? $gateway_rows : true;
        $native_grants = self::exists( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}getmcp_upstream_connections WHERE server_id = %d", $id ) );
        $legacy_grants = Upgrade180Store::SEPARATE === $store ? self::exists( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}getmcp_extensions_upstream_connections WHERE server_id = %d", $id ) ) : ( false === $store ? false : null );
        $any_grants = true === $native_grants || true === $legacy_grants ? true : ( false === $native_grants && false === $legacy_grants ? false : null );
        $features = false === $switches ? array() : ( is_array( $switches ) ? ( $switches['features'] ?? null ) : null );
        $context = array(
            'reviewed_core' => $reviewed,
            'oauth_enabled' => false === $enabled && is_array( $features ) && ( ! array_key_exists( 'native_oauth', $features ) || true === $features['native_oauth'] ),
            // Any legacy gateway conservatively blocks conversion until delegation is compatible.
            'gateway_member' => $gateway_risk,
            'oauth_clients' => self::exists( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}getmcp_oauth_clients WHERE server_id = %d", $id ) ),
            'upstream_grants' => $any_grants,
            'has_content' => self::exists( $wpdb->prepare( "SELECT (SELECT COUNT(*) FROM {$wpdb->prefix}getmcp_tools WHERE server_id = %d) + (SELECT COUNT(*) FROM {$wpdb->prefix}getmcp_resources WHERE server_id = %d) + (SELECT COUNT(*) FROM {$wpdb->prefix}getmcp_prompts WHERE server_id = %d)", $id, $id, $id ) ),
            'oauth_grants' => null,
            'eligible_users' => false,
        );
        if ( $reviewed ) {
            $native = ( new \GetMCP\Core\ServerManager() )->get( $id );
            if ( $native ) {
                $resource = \GetMCP\Auth\FirstPartyOAuth::canonical_resource( $native );
                if ( is_string( $resource ) && '' !== $resource ) {
                    $context['oauth_grants'] = self::exists( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}getmcp_oauth_tokens WHERE resource = %s OR client_id IN (SELECT id FROM {$wpdb->prefix}getmcp_oauth_clients WHERE server_id = %d)", $resource, $id ) );
                }
            }
        }
        $auth = json_decode( $server['auth_config'] ?? '', true );
        $ids = is_array( $auth ) ? ( $auth['allowed_user_ids'] ?? null ) : null;
        if ( is_array( $ids ) && array_is_list( $ids ) ) {
            $context['eligible_users'] = true;
            foreach ( $ids as $user ) {
                if ( ! is_int( $user ) || $user <= 0 || ! get_userdata( $user ) || ! user_can( $user, 'read' ) ) { $context['eligible_users'] = false; break; }
            }
        }
        $plan = Upgrade180Plan::classify( $server, $context );
        $plan['id'] = $id;
        $plan['revision'] = hash_hmac( 'sha256', wp_json_encode( array( $server, $context ) ), wp_salt( 'auth' ) );
        return $plan;
    }

    /** Returns null on a failed query, which the planner treats as unknown. */
    private static function exists( string $query ): ?bool {
        global $wpdb;
        $value = $wpdb->get_var( $query );
        return null === $value ? null : (int) $value > 0;
    }

    /** Read options directly so migration checks participate in the transaction. */
    private static function option( string $name ) {
        global $wpdb;
        $value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
        if ( '' !== $wpdb->last_error ) { return null; }
        return null === $value ? false : maybe_unserialize( $value );
    }

    private static function transactional_tables(): bool {
        global $wpdb;
        $tables = array( $wpdb->options, $wpdb->prefix . 'getmcp_servers', $wpdb->prefix . 'getmcp_bundle_members', $wpdb->prefix . 'getmcp_tools', $wpdb->prefix . 'getmcp_resources', $wpdb->prefix . 'getmcp_prompts', $wpdb->prefix . 'getmcp_oauth_clients', $wpdb->prefix . 'getmcp_oauth_tokens', $wpdb->prefix . 'getmcp_upstream_connections' );
        if ( Upgrade180Store::SEPARATE === self::option( Upgrade180Store::OPTION ) ) { $tables[] = $wpdb->prefix . Upgrade180Store::LEGACY_SUFFIX; }
        foreach ( $tables as $table ) {
            $status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
            if ( ! is_array( $status ) || 'innodb' !== strtolower( (string) ( $status['Engine'] ?? '' ) ) ) { return false; }
        }
        return true;
    }

    /** @wp-test feature=compat.beta181 scenario=unreviewed-refusal */
    public static function reviewed_core_files(): bool {
        if ( ! defined( 'GETMCP_PATH' ) || ! Runtime::is_180_version() ) { return false; }
        if ( in_array( GETMCP_VERSION, array( '1.8.1-beta2', '1.9.0' ), true ) ) {
			// Never migrate an unreviewed beta or run with a rejected adapter. The
			// activation path may call this before Runtime::boot has run.
            $expected_profile = '1.9.0' === GETMCP_VERSION ? 'vendor-original-1.9.0' : 'vendor-original-1.8.1-beta2';
            if ( Runtime::is_reviewed_180() ) {
                if ( ! Runtime::ready() || $expected_profile !== Runtime::profile() ) { return false; }
			} else {
				$check = Runtime::inspect( GETMCP_PATH );
                if ( $expected_profile !== $check['profile'] || ! self::reviewed_adapter_files( $check['classes'], $check['profile'] ) ) { return false; }
			}
		}
        $manifest_file = GETMCP_EXTENSIONS_PATH . ( '1.9.0' === GETMCP_VERSION ? 'compatibility-1.9.0-migration.json' : ( '1.8.1-beta2' === GETMCP_VERSION ? 'compatibility-1.8.1-beta2-migration.json' : 'compatibility-1.8-migration.json' ) );
        $manifest = is_file( $manifest_file ) ? json_decode( file_get_contents( $manifest_file ), true ) : null;
        if ( ! is_array( $manifest ) || count( $manifest ) !== 14 ) { return false; }
        foreach ( $manifest as $file => $expected ) {
            $path = GETMCP_PATH . $file;
            if ( ! is_file( $path ) || ! hash_equals( $expected, hash( 'sha256', str_replace( "\r\n", "\n", file_get_contents( $path ) ) ) ) ) { return false; }
        }
        return true;
    }

	public static function reviewed_core(): bool {
        if ( ! self::reviewed_core_files() ) { return false; }
        foreach ( array(
            '\\GetMCP\\Core\\ServerManager' => 'includes/core/class-server-manager.php',
            '\\GetMCP\\Core\\Server' => 'includes/core/class-server.php',
            '\\GetMCP\\Auth\\ServerUserAccess' => 'includes/auth/class-server-user-access.php',
            '\\GetMCP\\Auth\\FirstPartyOAuth' => 'includes/auth/class-first-party-oauth.php',
            '\\GetMCP\\Auth\\McpAuth' => 'includes/auth/class-mcp-auth.php',
            '\\GetMCP\\Auth\\OAuthProvider' => 'includes/auth/class-oauth-provider.php',
            '\\GetMCP\\Auth\\OAuthProxy' => 'includes/auth/class-oauth-proxy.php',
            '\\GetMCP\\Gateway\\McpGateway' => 'includes/gateway/class-mcp-gateway.php',
        ) as $class => $file ) {
            if ( ! class_exists( $class ) ) { return false; }
            $loaded = realpath( ( new \ReflectionClass( $class ) )->getFileName() );
            $expected = realpath( GETMCP_PATH . $file );
			if ( '\\GetMCP\\Core\\ServerManager' === $class && Runtime::is_reviewed_180() ) {
				if ( ! self::reviewed_adapter( $class ) ) { return false; }
				continue;
			}
            if ( ! $expected || $loaded !== $expected ) { return false; }
        }
		if ( Runtime::is_reviewed_180() && ! self::reviewed_adapter( '\\GetMCP\\Protocol\\JsonRpcRouter' ) ) { return false; }
		if ( Runtime::is_reviewed_180() && ! self::reviewed_adapter( '\\GetMCP\\Execution\\ToolExecutor' ) ) { return false; }
		if ( Runtime::is_reviewed_180() && ! self::reviewed_adapter( '\\GetMCP\\Protocol\\ToolsCallHandler' ) ) { return false; }
		if ( Runtime::is_reviewed_180() && ! self::reviewed_adapter( '\\GetMCP\\Api\\ServersController' ) ) { return false; }
		if ( Runtime::is_reviewed_180() && ! self::reviewed_adapter( '\\GetMCP\\Builtin\\BuiltinTools' ) ) { return false; }
        if ( Runtime::is_reviewed_190() && ! self::reviewed_adapter( '\\GetMCP\\Gateway\\FeatureHandler' ) ) { return false; }
        return true;
    }

	private static function reviewed_adapter( string $class ): bool {
		$adapters = self::adapters();
		if ( ! isset( $adapters[$class] ) || ! class_exists( $class ) ) { return false; }
		list( $relative, $expected_hash ) = $adapters[$class];
		$path = GETMCP_EXTENSIONS_PATH . $relative;
		if ( ! is_file( $path ) || realpath( ( new \ReflectionClass( $class ) )->getFileName() ) !== realpath( $path ) ) { return false; }
		return hash_equals( $expected_hash, hash( 'sha256', str_replace( "\r\n", "\n", file_get_contents( $path ) ) ) );
	}

	/** Verify the mapped adapter bytes before any replacement autoloader is registered. */
	public static function reviewed_adapter_files( array $classes, ?string $profile = null ): bool {
		$adapters = self::adapters( $profile );
		if ( ! $adapters ) { return false; }
		foreach ( $adapters as $class => $adapter ) {
			list( $relative, $expected_hash ) = $adapter;
			if ( ( $classes[ltrim( $class, '\\' )] ?? null ) !== $relative ) { return false; }
			$path = GETMCP_EXTENSIONS_PATH . $relative;
			if ( ! is_file( $path ) || ! hash_equals( $expected_hash, hash( 'sha256', str_replace( "\r\n", "\n", file_get_contents( $path ) ) ) ) ) { return false; }
		}
		return true;
	}
}
