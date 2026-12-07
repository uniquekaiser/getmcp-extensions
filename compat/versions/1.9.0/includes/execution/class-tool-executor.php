<?php
/**
 * Tool execution orchestrator.
 *
 * @package GetMCP
 * @since   1.0.0
 */

namespace GetMCP\Execution;

use GetMCP\Auth\McpAuth;
use GetMCP\Core\Server;
use GetMCP\Core\Tool;
use GetMCP\Licensing\CallCounter;
use GetMCP\Licensing\LicenseTier;
use GetMCP\Licensing\QuotaExceededException;
use GetMCP\Security\HealthData;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates the full tool execution lifecycle.
 *
 * Takes a Tool model and arguments, resolves parameters, injects auth,
 * makes the HTTP request, transforms the response, and returns MCP
 * content blocks.
 *
 * @since 1.0.0
 */
class ToolExecutor {

	/**
	 * Execute a tool with the given arguments.
	 *
	 * @since  1.0.0
	 * @param  Tool                 $tool      Tool to execute.
	 * @param  array<string, mixed> $arguments MCP tool arguments.
	 * @param  bool                 $use_test  Whether to use test credentials.
	 * @param  Server|null          $server    Server that owns the tool.
	 * @param  bool                 $delegated True when a Gateway or bundle routed the call.
	 * @return array<string, mixed> MCP result with content blocks.
	 * @throws \RuntimeException When execution fails.
	 */
	public function execute( Tool $tool, array $arguments, bool $use_test = false, ?Server $server = null, bool $delegated = false ): array {
		// Tier-quota gate. Test runs from the ToolEditor are exempt — they
		// don't represent live MCP traffic and shouldn't burn a customer's
		// monthly budget while iterating on a tool.
		if ( ! $use_test ) {
			self::enforce_call_quota();
		}
		if ( \GetMCPExtensions\GoogleHealth::protects( $tool, $server ) ) {
			return \GetMCPExtensions\GoogleHealth::execute( $tool, $arguments, $use_test, $server );
		}

		/*
		 * Connector tools (mailbox, database) reach something that is not a
		 * REST API, so steps 1, 2 and 4 — parameter resolution into
		 * a URL, HTTP auth injection, and the HTTP call — are replaced by a
		 * connector executor. Everything else in this method is deliberately
		 * shared: the quota gate above, the response cache, the transform and
		 * PII redaction, byte accounting and call counting all behave
		 * identically for every kind of tool, and the caller's rate limiting,
		 * scope checks and logging never learn there is a difference.
		 */
		$is_connector = 'http' !== $tool->tool_type;
		$personal = null;

		if ( $is_connector ) {
			$request = array();
		} else {
			// Step 1: Resolve parameters into a request object. Server connection
			// variables (account subdomains, data-center codes — fixed or read
			// from the caller's request headers) fill any {{name}} placeholders
			// the arguments didn't.
			self::require_header_variables( $tool, $server );
			$resolver = new ParameterResolver();
			// Caller identity only for a tool that asks for it: get_userdata() is a query.
			$caller   = false !== strpos( $tool->endpoint_url . (string) $tool->headers . (string) $tool->body_template, 'caller_' ) ? McpAuth::caller_variables() : array();
			$request  = $resolver->resolve( $tool, $arguments, null !== $server ? $server->resolve_request_variables() : array(), $caller );
			self::require_literal_health_host( $tool, $request );

			// Step 2: Inject authentication credentials.
			$auth_injector = new AuthInjector();
			// A personal provider grant is independently bound to the member and
			// WordPress user. Otherwise retain core's delegated-auth safeguards.
			$personal = \GetMCPExtensions\PublicGateway180::inject( $request, $server, $tool, $delegated );
			if ( null === $personal ) { $personal = \GetMCPExtensions\ProviderExecution::inject( $request, $server, $tool, $arguments, $use_test ); }
			$request  = null !== $personal ? $personal : $auth_injector->inject( $request, $use_test, $server, $delegated );
		}

		// Step 3: Check response cache (production calls only).
		$cache_key        = null;
		$effective_cache  = $tool->get_effective_cache_ttl();
		// WHY: an ability's answer depends on who asked (each user sees their
		// own drafts, orders, profile), and the cache key has no user in it.
		// Caching would hand one user's result to the next caller.
		// WHY: health records must not outlive the call, and a cached copy
		// sits in wp_options where any backup or DB dump carries it.
		$is_health = HealthData::is_health_tool( $tool ) || \GetMCPExtensions\ProviderPrivacy::sensitive( $tool, $server );
		if ( 'ability' === $tool->tool_type || $is_health ) {
			$effective_cache = 0;
		}
		if ( ! $use_test && $effective_cache > 0 ) {
			// WHY: the answer also depends on who is asking and on header
			// variables (per-user OAuth token, passed-through bearer/basic/key,
			// caller subdomain). Those live in the resolved request, so it is
			// part of the key. sha256 because a credential goes into the hash.
			$cache_material = $tool->id . '|' . wp_json_encode( $arguments ) . '|' . wp_json_encode( $request );
			if ( null !== $personal ) { $cache_material .= '|' . \GetMCPExtensions\ProviderExecution::identity( $server ); }
			$cache_key = 'getmcp_resp_' . hash( 'sha256', $cache_material );
			$cached    = get_transient( $cache_key );

			if ( false !== $cached ) {
				// Per the tier policy, cache hits count as successful tool calls.
				CallCounter::increment();
				return $cached;
			}
		}

		// Step 4: Talk to the upstream — an HTTP API, or a connector.
		if ( $is_connector ) {
			$response = self::run_connector( $tool, $arguments, $server );
		} else {
			$http_client = new HttpClient();
			$response    = $http_client->request( $request, $tool->get_effective_timeout(), \GetMCPExtensions\ProviderExecution::retries( $tool ), $tool->retry_backoff, $tool->ssl_verify );
		}

		// Step 5: Transform the response into MCP content blocks.
		// Pass the server so per-server PII redaction can scrub PII from
		// the response before it ever reaches the AI client.
		$transformer = new ResponseTransformer();
		$content     = $transformer->transform( $tool, $response, $server );

		$status_code = (int) ( $response['status_code'] ?? 0 );
		$is_error    = $status_code >= 400;

		$busy = $is_connector ? null : self::upstream_busy_text( $status_code, (array) ( $response['headers'] ?? array() ) );
		if ( null !== $busy ) {
			array_unshift( $content, array( 'type' => 'text', 'text' => $busy ) );
		}

		$result = array( 'content' => $content );
		if ( $is_error ) {
			// MCP clients (and our analytics) need to know the call didn't semantically succeed
			// even though HTTP completed — per MCP spec, `isError` signals a tool-level error.
			$result['isError'] = true;
		}
		$result   = \GetMCPExtensions\ProtocolEnvelope::for_tool( $tool, $result );
		$is_error = ! empty( $result['isError'] );
		if ( ! $is_error ) {
			\GetMCPExtensions\ProviderExecution::record( $server, $tool, $arguments, $response, $use_test );
		}
		// Sideband: caller (ToolsCallHandler) strips these before returning
		// to the MCP client. Used so the analytics hook receives the real
		// upstream status / byte counts / replay payload instead of
		// hardcoded values.
		$result['_http_status']     = $status_code;
		$result['_upstream_bytes']  = isset( $response['body'] ) ? strlen( (string) $response['body'] ) : 0;
		$result['_delivered_bytes'] = self::sum_content_bytes( $result['content'] ?? array() );
		$result['_replay_data']     = $is_health ? null : self::build_replay_data( $request, $response );

		// Step 6: Store in cache if enabled. Only cache successful responses — caching a 4xx/5xx
		// would pin a transient upstream failure to every caller for the full TTL.
		if ( $cache_key && ! $is_error ) {
			set_transient( $cache_key, $result, $effective_cache );
		}

		// Tier policy A3: count successful tool calls (cache hits already
		// counted above). Failures are not counted, so a flaky upstream
		// doesn't burn the customer's quota.
		if ( ! $use_test && ! $is_error ) {
			CallCounter::increment();
		}

		return $result;
	}

	/**
	 * Run a connector tool and return an HTTP-shaped response.
	 *
	 * Connectors are resolved here rather than through a registry because
	 * there are few of them and each is a distinct product feature; the
	 * resources layer resolves its own non-HTTP sources the same way, with a
	 * switch over a stored discriminator.
	 *
	 * The server is reloaded when the caller did not supply one (the tool
	 * test panel does not), because a connector's connection settings live on
	 * the server and without them there is nothing to connect to.
	 *
	 * @since 1.5.0
	 *
	 * @param Tool                 $tool      Tool being executed.
	 * @param array<string, mixed> $arguments Validated arguments.
	 * @param Server|null          $server    Owning server, if the caller had it.
	 * @param bool                 $as_tester Admin test panel run: abilities run as the admin testing.
	 * @return array{status_code:int, headers:array<string,string>, body:string}
	 */
	private static function run_connector( Tool $tool, array $arguments, ?Server $server, bool $as_tester = false ): array {
		if ( null === $server && $tool->server_id > 0 ) {
			$manager = new \GetMCP\Core\ServerManager();
			$loaded  = $manager->get( $tool->server_id );
			$server  = ( $loaded instanceof Server ) ? $loaded : null;
		}

		switch ( $tool->tool_type ) {
			case 'mailbox':
				$executor = new \GetMCP\Mail\MailboxExecutor();
				return $executor->execute( $tool, $arguments, $server );

			case 'database':
				$executor = new \GetMCP\Sql\SqlExecutor();
				return $executor->execute( $tool, $arguments, $server );

			case 'ftp':
				$executor = new \GetMCP\Ftp\FtpExecutor();
				return $executor->execute( $tool, $arguments, $server );

			case 'ability':
				return ( new AbilityRunner() )->run( $tool, $arguments, $server, $as_tester );

			default:
				return array(
					'status_code' => 502,
					'headers'     => array( 'content-type' => 'application/json' ),
					'body'        => (string) wp_json_encode(
						array(
							'error' => sprintf( 'This tool needs the "%s" connector, which this version of GetMCP does not provide.', $tool->tool_type ),
						)
					),
				);
		}
	}

	/**
	 * Throw if the site has consumed its monthly call quota for the
	 * current period.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 * @throws QuotaExceededException When the quota is exhausted.
	 */
	public static function enforce_call_quota(): void {
		$tier = LicenseTier::current();

		if ( $tier->is_unlimited() ) {
			return;
		}

		$period = CallCounter::current_period();
		if ( $period['count'] < $tier->call_quota() ) {
			return;
		}

		$retry_after_ts = strtotime( $period['period_end'] );
		$retry_after    = false !== $retry_after_ts ? max( 0, $retry_after_ts - time() ) : 0;

		throw new QuotaExceededException(
			sprintf(
				/* translators: %d: monthly quota count. */
				__( 'Monthly call quota exceeded (%d). Upgrade your GetMCP plan to continue.', 'getmcp' ),
				$tier->call_quota()
			),
			$retry_after,
			$tier->upgrade_url()
		);
	}

	/**
	 * Execute a tool for testing (returns full debug data).
	 *
	 * @since  1.0.0
	 * @param  Tool                 $tool      Tool to test.
	 * @param  array<string, mixed> $arguments MCP tool arguments.
	 * @return array<string, mixed> Full debug response.
	 */
	/** @wp-test feature=compat.beta181 scenario=debug-redaction */
	public function execute_test( Tool $tool, array $arguments, ?Server $server = null ): array {
		$start_time = microtime( true );
		if ( \GetMCPExtensions\GoogleHealth::protects( $tool, $server ) ) {
			$result = \GetMCPExtensions\GoogleHealth::execute( $tool, $arguments, true, $server );
			return array( 'outbound_request' => array( 'privacy' => 'Health request omitted.' ), 'raw_response' => null, 'mcp_output' => $result, 'timing' => array( 'total_ms' => (int) ( ( microtime( true ) - $start_time ) * 1000 ) ) );
		}

		// A connector tool has no URL to resolve and no HTTP auth to inject;
		// the Test panel runs it through the same executor production does,
		// and the "outbound request" it shows is the action and its arguments.
		if ( 'http' !== $tool->tool_type ) {
			$outbound_request = array(
				'url'     => '',
				'method'  => strtoupper( $tool->tool_type ) . ' ' . $tool->handler,
				'headers' => array(),
				'body'    => self::mask_sensitive_body( $arguments ),
			);

			$response = self::run_connector( $tool, $arguments, $server, true );

			return $this->test_result( $tool, $server, $outbound_request, $response, $start_time );
		}

		// Step 1: Resolve parameters (connection variables included, so the
		// admin Test panel exercises the same URL production will use;
		// header-sourced variables read the admin's own request headers).
		self::require_header_variables( $tool, $server );
		$resolver = new ParameterResolver();
		$request  = $resolver->resolve( $tool, $arguments, null !== $server ? $server->resolve_request_variables() : array() );
		self::require_literal_health_host( $tool, $request );

		// Step 2: Inject test credentials from server (falls back to production creds if test creds not set).
		$auth_injector = new AuthInjector();
		$request       = \GetMCPExtensions\ProviderExecution::inject( $request, $server, $tool, $arguments, true ) ?? $auth_injector->inject( $request, true, $server );

		// Step 3: Build debug output of outbound request. Credentials are masked
		// here, not in the UI: whatever this array holds reaches the browser's
		// network tab, HAR exports and extensions.
		$outbound_request = array(
			'url'     => self::mask_sensitive_url( (string) $request['url'] ),
			'method'  => $request['method'],
			'headers' => self::mask_sensitive_headers( $request['headers'] ),
			'body'    => self::mask_sensitive_body( $request['body'] ),
		);

		// Step 4: Make the HTTP request (with retry logic).
		$http_client = new HttpClient();

		try {
			$response = $http_client->request( $request, $tool->get_effective_timeout(), \GetMCPExtensions\ProviderExecution::retries( $tool ), $tool->retry_backoff, $tool->ssl_verify );
		} catch ( \Throwable $e ) {
			$total_ms = (int) ( ( microtime( true ) - $start_time ) * 1000 );

			return array(
				'outbound_request' => $outbound_request,
				'raw_response'     => null,
				'mcp_output'       => array(
					'content' => array(
						array(
							'type' => 'text',
							'text' => $e->getMessage(),
						),
					),
					'isError' => true,
				),
				'timing'           => array(
					'total_ms' => $total_ms,
				),
				'error'            => $e->getMessage(),
			);
		}

		return $this->test_result( $tool, $server, $outbound_request, $response, $start_time );
	}

	/**
	 * Shape a raw upstream response into the Test panel's debug envelope.
	 *
	 * Shared by the HTTP and connector test paths so both preview exactly
	 * what a real MCP client would see, per-server PII redaction included.
	 *
	 * @since 1.6.0
	 *
	 * @param Tool                 $tool             Tool under test.
	 * @param Server|null          $server           Owning server.
	 * @param array<string, mixed> $outbound_request What was sent, for display.
	 * @param array<string, mixed> $response         Upstream response.
	 * @param float                $start_time       microtime(true) at the start of the test.
	 * @return array<string, mixed>
	 */
	private function test_result( Tool $tool, ?Server $server, array $outbound_request, array $response, float $start_time ): array {
		// Step 5: Transform response.
		// Same per-server PII redaction as the production path so admin
		// "Test tool" runs preview exactly what real MCP clients would see.
		$transformer = new ResponseTransformer();
		$content     = $transformer->transform( $tool, $response, $server );

		$total_ms   = (int) ( ( microtime( true ) - $start_time ) * 1000 );
		$status     = (int) ( $response['status_code'] ?? 0 );
		$is_error   = $status >= 400;
		$diagnostic = null;

		if ( $is_error ) {
			// A connector's error body already carries the diagnosis; the
			// HTTP status table would only add "Server Error (502)" noise.
			$diagnostic = 'http' === $tool->tool_type
				? $this->diagnostic_for_status( $status, $outbound_request )
				: self::connector_diagnostic( $response );
		}

		$mcp_output = array( 'content' => $content );
		if ( $is_error ) {
			$mcp_output['isError'] = true;
		}

		return array(
			'outbound_request' => $outbound_request,
			'raw_response'     => array(
				'status_code' => $response['status_code'],
				// Set-Cookie can carry a live upstream session.
				'headers'     => self::mask_sensitive_headers( (array) ( $response['headers'] ?? array() ) ),
				'body'        => $response['body'],
			),
			'mcp_output'       => $mcp_output,
			'diagnostic'       => $diagnostic,
			'timing'           => array(
				'total_ms'    => $total_ms,
				'response_ms' => $response['timing'] ?? 0,
			),
		);
	}

	/**
	 * The error sentence a connector put in its response body.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $response Connector response.
	 * @return string|null
	 */
	private static function connector_diagnostic( array $response ): ?string {
		$decoded = json_decode( (string) ( $response['body'] ?? '' ), true );

		return is_array( $decoded ) && is_string( $decoded['error'] ?? null ) ? $decoded['error'] : null;
	}

	/**
	 * Return a human-readable diagnostic message for a failed HTTP status code.
	 *
	 * @since  1.0.0
	 * @param  int                  $status          HTTP status code.
	 * @param  array<string, mixed> $outbound_request Resolved outbound request (for context).
	 * @return string
	 */
	/**
	 * What the AI app reads first when the API behind a tool is refusing
	 * calls (429) or unavailable (503), or null for any other status.
	 *
	 * Every caller of a server shares the owner's API key, so this is the
	 * API's own limit, not the caller's: the AI app and the person behind it
	 * must not take it for their GetMCP limit, and should wait as long as the
	 * API asked rather than retry at once.
	 *
	 * @since 1.9.0
	 * @param int                  $status  Upstream HTTP status.
	 * @param array<string, mixed> $headers Upstream response headers, lower-case names.
	 */
	public static function upstream_busy_text( int $status, array $headers ): ?string {
		if ( 429 !== $status && 503 !== $status ) {
			return null;
		}
		$seconds = HttpClient::retry_after_seconds( $headers['retry-after'] ?? '' );
		$wait    = null === $seconds
			? __( 'Wait a minute before trying again.', 'getmcp' )
			/* translators: %d: seconds */
			: sprintf( _n( 'It asked to wait %d second before trying again.', 'It asked to wait %d seconds before trying again.', $seconds, 'getmcp' ), $seconds );

		return 429 === $status
			/* translators: %s: "It asked to wait N seconds before trying again." */
			? sprintf( __( 'The API this tool uses is refusing calls right now: it received too many (HTTP 429). This is that API\'s own limit, shared by everyone who uses this tool, not the limit on your key. %s', 'getmcp' ), $wait )
			/* translators: %s: "It asked to wait N seconds before trying again." */
			: sprintf( __( 'The API this tool uses is unavailable right now (HTTP 503). %s', 'getmcp' ), $wait );
	}

	private function diagnostic_for_status( int $status, array $outbound_request ): string {
		$url = $outbound_request['url'] ?? '';

		return match ( true ) {
			$status === 400 => 'Bad Request — the API rejected the request. Check your parameter names and values match what the API expects.',
			$status === 401 => 'Unauthorized — authentication failed. Go to Server Settings → Authentication and verify your credentials are correct.',
			$status === 403 => 'Forbidden — your credentials are valid but do not have permission for this endpoint.',
			$status === 404 => "Not Found — the endpoint URL was not found: $url. Check the URL for typos and verify any path parameters are correct.",
			$status === 405 => 'Method Not Allowed — the API does not support this HTTP method for this endpoint. Check the HTTP method selector.',
			$status === 409 => 'Conflict — the request conflicts with existing data (e.g., duplicate resource).',
			$status === 422 => 'Unprocessable Entity — the API rejected the request data. Check your parameter names and types match the API specification.',
			$status === 429 => 'Rate Limited — too many requests. Wait a moment and try again.',
			$status >= 500  => "Server Error ($status) — the external API returned a server error. This is likely an issue on the API provider's end.",
			default         => "HTTP $status — the request was not successful.",
		};
	}

	/**
	 * Build the per-call session-replay payload.
	 *
	 * Captures the outbound HTTP request (with auth headers masked) and
	 * the raw upstream response (status / headers / body) so the Logs
	 * page detail drawer can replay the full data flow after the fact.
	 *
	 * Bodies are truncated at MAX_BODY_BYTES so an unexpectedly large
	 * response (megabyte-scale binary, malformed JSON, etc.) can't bloat
	 * the call_logs table. Truncation is signaled with a sentinel field
	 * so the UI can show "…truncated" rather than silently lying.
	 *
	 * @since  1.14.0
	 * @param  array<string, mixed> $request  Outbound request shape from ParameterResolver / AuthInjector.
	 * @param  array<string, mixed> $response Upstream HTTP response shape from HttpClient.
	 * @return array{outbound:array<string,mixed>, upstream:array<string,mixed>}
	 */
	private static function build_replay_data( array $request, array $response ): array {
		$max_body = 65536; // 64 KB per side

		// Replay is captured before HttpClient encodes, so the body is still the
		// PHP structure ParameterResolver built — a bare (string) cast on it
		// printed the literal "Array" in the admin replay panel. Mirror
		// HttpClient::request(): JSON content types are wp_json_encode()d,
		// anything else is form-encoded the way wp_remote_request() would.
		$outbound_body = self::mask_sensitive_body( $request['body'] ?? '' );
		if ( is_array( $outbound_body ) || is_object( $outbound_body ) ) {
			$content_type  = (string) ( $request['headers']['Content-Type'] ?? '' );
			$outbound_body = false !== strpos( $content_type, 'application/json' )
				? (string) wp_json_encode( $outbound_body )
				: http_build_query( (array) $outbound_body );
		}

		$outbound_body  = (string) $outbound_body;
		$outbound_trunc = strlen( $outbound_body ) > $max_body;
		if ( $outbound_trunc ) {
			$outbound_body = substr( $outbound_body, 0, $max_body );
		}

		$upstream_body = (string) ( $response['body'] ?? '' );
		$upstream_trunc = strlen( $upstream_body ) > $max_body;
		if ( $upstream_trunc ) {
			$upstream_body = substr( $upstream_body, 0, $max_body );
		}

		return array(
			'outbound' => array(
				'url'          => self::mask_sensitive_url( (string) ( $request['url'] ?? '' ) ),
				'method'       => strtoupper( (string) ( $request['method'] ?? 'GET' ) ),
				'headers'      => self::mask_sensitive_headers( (array) ( $request['headers'] ?? array() ) ),
				'body'         => $outbound_body,
				'body_truncated' => $outbound_trunc,
			),
			'upstream' => array(
				'status_code'  => isset( $response['status_code'] ) ? (int) $response['status_code'] : 0,
				// Masked too: Set-Cookie (and any echoed token) from the
				// upstream is a credential the same way a request header is.
				'headers'      => self::mask_sensitive_headers( (array) ( $response['headers'] ?? array() ) ),
				'body'         => $upstream_body,
				'body_truncated' => $upstream_trunc,
			),
		);
	}

	/**
	 * Mask credential-bearing query parameters in a URL before it is stored.
	 *
	 * An api-key auth configured with `location: query` writes the live key
	 * into the request URL; without this, replay_data persists it verbatim.
	 * The query string is rewritten pair-by-pair (never parse_str) so key
	 * order, duplicates and encoding of untouched parameters survive.
	 *
	 * @since  1.4.0
	 * @param  string $url Full request URL.
	 * @return string URL with sensitive query values replaced by `***`.
	 */
	private static function mask_sensitive_url( string $url ): string {
		$query_pos = strpos( $url, '?' );
		if ( false === $query_pos ) {
			return $url;
		}

		$base  = substr( $url, 0, $query_pos );
		$query = substr( $url, $query_pos + 1 );

		$fragment = '';
		$frag_pos = strpos( $query, '#' );
		if ( false !== $frag_pos ) {
			$fragment = substr( $query, $frag_pos );
			$query    = substr( $query, 0, $frag_pos );
		}

		return $base . '?' . self::mask_query_pairs( $query ) . $fragment;
	}

	/**
	 * Mask sensitive values in an `a=1&b=2` string, pair by pair.
	 *
	 * @since  1.8.0
	 * @param  string $query Query string or form-encoded body, no leading `?`.
	 * @return string Same string with sensitive values replaced by `***`.
	 */
	private static function mask_query_pairs( string $query ): string {
		$pairs = explode( '&', $query );
		foreach ( $pairs as $i => $pair ) {
			$eq   = strpos( $pair, '=' );
			$name = false === $eq ? $pair : substr( $pair, 0, $eq );
			if ( '' !== $name && self::is_sensitive_name( rawurldecode( $name ) ) ) {
				$pairs[ $i ] = $name . '=***';
			}
		}
		return implode( '&', $pairs );
	}

	/**
	 * Mask credential fields in an outbound request body for display and logs.
	 *
	 * A parameter mapped to the body, or a body template captured from an
	 * imported cURL command, can carry `client_secret`, `api_key` or a
	 * password. Arrays are walked by key at every depth, and everything under
	 * a credential key counts as part of it ({"credentials": {"pw": …}},
	 * {"api_keys": [ … ]}); a raw JSON string is decoded, masked and
	 * re-encoded; XML is masked by element name, inside credential elements
	 * too; a form-encoded string is masked pair by pair.
	 *
	 * @since  1.8.0
	 * @param  mixed $body  Body as ParameterResolver built it, or tool arguments.
	 * @param  bool  $under True when $body sits under a credential key.
	 * @return mixed Same shape with sensitive values replaced by `***`.
	 */
	private static function mask_sensitive_body( mixed $body, bool $under = false ): mixed {
		if ( is_object( $body ) ) {
			$body = (array) $body;
		}

		if ( is_array( $body ) ) {
			foreach ( $body as $key => $value ) {
				$secret = $under || ( is_string( $key ) && self::is_sensitive_name( $key ) );
				if ( is_array( $value ) || is_object( $value ) ) {
					$body[ $key ] = self::mask_sensitive_body( $value, $secret );
				} elseif ( $secret && null !== $value ) {
					$body[ $key ] = '***';
				}
			}
			return $body;
		}

		if ( ! is_string( $body ) || '' === $body ) {
			return $body;
		}

		$decoded = json_decode( $body, true );
		if ( is_array( $decoded ) ) {
			return (string) wp_json_encode( self::mask_sensitive_body( $decoded ) );
		}

		// XML: mask the text of leaf elements whose local name is sensitive, e.g. <ns:Password>x</ns:Password>,
		// and every value inside a credential element (<Credentials><Pw>x</Pw></Credentials>).
		if ( str_starts_with( ltrim( $body ), '<' ) ) {
			$body = self::mask_xml_containers( $body, static fn( string $local, string $value ): ?string => '' !== trim( $value ) ? '***' : null );
			return preg_replace_callback(
				'/<([A-Za-z_][\w:.-]*)(\s[^>]*)?>([^<]*)<\/\1>/',
				static function ( array $m ): string {
					$local = substr( (string) strrchr( ':' . $m[1], ':' ), 1 );
					return self::is_sensitive_param( $local ) ? '<' . $m[1] . $m[2] . '>***</' . $m[1] . '>' : $m[0];
				},
				$body
			) ?? $body;
		}

		// shortcut: plain-text bodies are not parsed; mask them if a tool ever ships credentials that way.
		if ( 1 === preg_match( '/^[^\s=&<>{}]+=[^\s]*$/', $body ) ) {
			return self::mask_query_pairs( $body );
		}

		return $body;
	}

	/**
	 * A key name that is, or sits inside, a credential.
	 *
	 * is_sensitive_param() applied to the whole name and to each part of a
	 * nested one: `credentials[pw]` or `auth.pw` in a form or query string is
	 * a password even though neither whole name says so.
	 *
	 * @since  1.9.0
	 * @param  string $name Key name, decoded.
	 * @return bool
	 */
	public static function is_sensitive_name( string $name ): bool {
		foreach ( array_merge( array( $name ), preg_split( '/[\[\].]+/', $name, -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) as $part ) {
			if ( self::is_sensitive_param( $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace the values inside every XML element whose name is a credential.
	 *
	 * For <Credentials><User>ada</User><Pw>x</Pw></Credentials>, a leaf-name
	 * rule sees only User and Pw; every text, CDATA and attribute value inside
	 * a credential element belongs to the credential. Elements are taken
	 * innermost first, so a harmless outer element never hides one inside it.
	 * Shared by the call log and the export files (ServerTransfer).
	 *
	 * @since  1.9.0
	 * @param  string                                  $xml  Markup.
	 * @param  callable(string, string): (string|null) $mask Given the credential element's local name and
	 *                                                       one value, returns its replacement or null to keep it.
	 * @return string
	 */
	public static function mask_xml_containers( string $xml, callable $mask ): string {
		preg_match_all( '/<([A-Za-z_][\w:.-]*)(?:\s[^>]*)?>/', $xml, $opens, PREG_OFFSET_CAPTURE | PREG_SET_ORDER );
		foreach ( array_reverse( $opens ) as $open ) {
			$local = substr( (string) strrchr( ':' . $open[1][0], ':' ), 1 );
			if ( str_ends_with( $open[0][0], '/>' ) || ! self::is_sensitive_name( $local ) ) {
				continue;
			}
			$start = $open[0][1] + strlen( $open[0][0] );
			if ( 1 !== preg_match( '/<\/' . preg_quote( $open[1][0], '/' ) . '\s*>/', $xml, $close, PREG_OFFSET_CAPTURE, $start ) ) {
				continue;
			}
			$inner = substr( $xml, $start, $close[0][1] - $start );
			if ( ! str_contains( $inner, '<' ) ) {
				continue; // A leaf: each caller's own element rule covers it.
			}

			// Sentinels make the first and last text runs look like every other `>text<` run.
			$masked = (string) preg_replace_callback(
				'/<!\[CDATA\[([\s\S]*?)\]\]>|(=\s*)(["\'])(.*?)\3|>([^<]*)(?=<)/',
				static function ( array $p ) use ( $mask, $local ): string {
					if ( str_starts_with( $p[0], '<![CDATA[' ) ) {
						return $mask( $local, $p[1] ) ?? $p[0];
					}
					if ( str_starts_with( $p[0], '=' ) ) {
						$new = $mask( $local, $p[4] );
						return null === $new ? $p[0] : $p[2] . $p[3] . $new . $p[3];
					}
					$new = '' === trim( $p[5] ) ? null : $mask( $local, trim( $p[5] ) );
					return null === $new ? $p[0] : '>' . $new;
				},
				'>' . $inner . '<'
			);

			$xml = substr( $xml, 0, $start ) . substr( $masked, 1, -1 ) . substr( $xml, $close[0][1] );
		}

		return $xml;
	}

	/**
	 * Decide whether a query-parameter name carries a credential.
	 *
	 * Public because the export files (ServerTransfer) must mask by the same
	 * rule the logs use, so the two can never disagree.
	 *
	 * @since  1.4.0
	 * @param  string $name Raw parameter name.
	 * @return bool True when the value must be masked.
	 */
	public static function is_sensitive_param( string $name ): bool {
		$normalized = str_replace( '-', '_', strtolower( $name ) );

		$exact = array( 'key', 'auth', 'sig', 'sas', 'password', 'passwd', 'pwd', 'secret', 'bearer', 'session', 'credential', 'credentials' );
		if ( in_array( $normalized, $exact, true ) ) {
			return true;
		}

		foreach ( array( 'api_key', 'apikey', 'token', 'secret', 'password', 'signature' ) as $needle ) {
			if ( str_contains( $normalized, $needle ) ) {
				return true;
			}
		}

		// `appkey`, `authkey`, `functions_key`… — but not `keyword`.
		return str_ends_with( $normalized, 'key' );
	}

	/**
	 * Mask sensitive HTTP header values for the replay payload.
	 *
	 * Auth credentials never belong in logs. We match a small allowlist
	 * of well-known header names case-insensitively (HTTP headers are
	 * case-insensitive per RFC 9110) and replace the value with `***`.
	 *
	 * @since  1.14.0
	 * @param  array<string, mixed> $headers Raw outbound headers.
	 * @return array<string, string> Headers with sensitive values masked.
	 */
	private static function mask_sensitive_headers( array $headers ): array {
		$out = array();
		foreach ( $headers as $name => $value ) {
			if ( self::is_sensitive_header( (string) $name ) ) {
				$out[ (string) $name ] = '***';
				continue;
			}
			// Some values arrive as arrays from wp_remote_request. Flatten
			// to a single string for consistent UI rendering.
			$out[ (string) $name ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		}
		return $out;
	}

	/**
	 * Decide whether a header name carries a credential.
	 *
	 * A fixed allowlist misses vendor-specific auth headers
	 * (X-Shopify-Access-Token, xi-api-key, x-functions-key, …), and every
	 * miss is a plaintext credential stored in replay_data. Names are
	 * normalized and matched by pattern; over-masking a benign header only
	 * dims a debug view, under-masking persists a secret.
	 *
	 * Public because ServerTransfer applies the same rule when a tool's
	 * headers are written into an export manifest — one definition of "this
	 * header carries a credential", not two that drift.
	 *
	 * @since  1.4.0
	 * @param  string $name Raw header name.
	 * @return bool True when the value must be masked.
	 */
	public static function is_sensitive_header( string $name ): bool {
		$normalized = str_replace( '-', '_', strtolower( $name ) );

		$exact = array( 'authorization', 'proxy_authorization', 'cookie', 'set_cookie', 'token', 'auth', 'x_auth' );
		if ( in_array( $normalized, $exact, true ) ) {
			return true;
		}

		foreach ( array( 'api_key', 'apikey', 'token', 'secret', 'session', 'signature', 'credential', 'password' ) as $needle ) {
			if ( str_contains( $normalized, $needle ) ) {
				return true;
			}
		}

		return str_ends_with( $normalized, '_key' );
	}

	/**
	 * Sum the byte size of an MCP content-block list as delivered to the
	 * AI client. Counts only the user-visible payload (text / data / uri),
	 * not the wrapping JSON-RPC envelope — that overhead is fixed and
	 * not interesting for the savings calculation.
	 *
	 * @since  1.13.0
	 * @param  array<int, array<string, mixed>> $content MCP content blocks.
	 * @return int Total bytes.
	 */
	private static function sum_content_bytes( array $content ): int {
		$total = 0;
		foreach ( $content as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			// An embedded file's bytes sit one level down, in resource.blob.
			if ( isset( $block['resource'] ) && is_array( $block['resource'] ) ) {
				$block = $block['resource'];
			}
			foreach ( array( 'text', 'data', 'uri', 'blob' ) as $key ) {
				if ( isset( $block[ $key ] ) && is_string( $block[ $key ] ) ) {
					$total += strlen( $block[ $key ] );
				}
			}
		}
		return $total;
	}

	/**
	 * Fail early — and helpfully — when a header-sourced variable is missing.
	 *
	 * When the tool references a variable configured as header-sourced and
	 * the request carries no usable value (header absent, or its value failed
	 * the URL-structure-safe charset) and no fixed fallback exists, the
	 * generic "was not resolved" error would leave the caller guessing.
	 * Naming the exact header lets an MCP client — or the model reading the
	 * error — fix its own configuration.
	 *
	 * @since  1.22.0
	 * @param  \GetMCP\Core\Tool $tool   Tool being executed.
	 * @param  Server|null       $server Owning server, when known.
	 * @return void
	 * @throws \RuntimeException When a required header-sourced variable has no value.
	 */
	private static function require_header_variables( $tool, ?Server $server ): void {
		if ( null === $server ) {
			return;
		}

		$header_vars = $server->get_header_variables();
		if ( empty( $header_vars ) ) {
			return;
		}

		$resolved = $server->resolve_request_variables();
		$haystack = $tool->endpoint_url . '|' . (string) $tool->headers;

		foreach ( $header_vars as $name => $header ) {
			if ( isset( $resolved[ $name ] ) ) {
				continue;
			}
			if ( false === strpos( $haystack, '{{' . $name . '}}' ) && false === strpos( $haystack, '{' . $name . '}' ) ) {
				continue;
			}
			throw new \RuntimeException(
				sprintf(
					/* translators: 1: variable name, 2: HTTP header name. */
					__( 'Tool execution failed: this server requires your account value for "%1$s". Send it in the "%2$s" request header (letters, numbers, dots, dashes and underscores only), configured in your MCP client\'s connection settings.', 'getmcp' ),
					$name,
					$header
				)
			);
		}

		$host = self::client_chosen_host( $tool, $header_vars, $resolved );
		if ( null === $host ) {
			return;
		}

		// The caller picks the host, so the stored credential would go
		// wherever the caller says: a header naming the caller's own server
		// receives the operator's key. The configuration itself is unsafe,
		// whether or not this request sent the header.
		if ( self::stores_upstream_credential( $server ) ) {
			throw new \RuntimeException(
				__( 'Tool execution failed: this server stores an upstream credential, so the API host cannot come from a request header. Make the connection variable in the host a fixed value, or remove the stored credential.', 'getmcp' )
			);
		}

		// The operator's network policy covers hosts the operator configured.
		// A host the caller chose may never be a private, loopback or cloud
		// metadata address, whatever that policy allows.
		if ( '' === $host || ! \GetMCP\Utils\UrlGuard::host_is_public( $host ) ) {
			throw new \RuntimeException(
				__( 'Tool execution failed: the host supplied in the request header is not a public address.', 'getmcp' )
			);
		}
	}

	/**
	 * The host a caller's request headers choose for this tool, if any.
	 *
	 * Null when no header-sourced variable sits in the URL's authority
	 * (scheme://authority/path). Otherwise the host of the authority with
	 * every connection variable filled in, or '' when it cannot be parsed.
	 *
	 * @since  1.8.0
	 * @param  \GetMCP\Core\Tool     $tool        Tool being executed.
	 * @param  array<string, string> $header_vars Variable name => header name.
	 * @param  array<string, string> $resolved    Every variable's value for this request.
	 * @return string|null
	 */
	private static function client_chosen_host( $tool, array $header_vars, array $resolved ): ?string {
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://([^/?\#]*)#i', (string) $tool->endpoint_url, $m ) ) {
			return null;
		}
		$authority = $m[1];

		$chosen = false;
		foreach ( array_keys( $header_vars ) as $name ) {
			if ( str_contains( $authority, '{{' . $name . '}}' ) || str_contains( $authority, '{' . $name . '}' ) ) {
				$chosen = true;
				break;
			}
		}
		if ( ! $chosen ) {
			return null;
		}

		foreach ( $resolved as $name => $value ) {
			if ( preg_match( '/[^A-Za-z0-9_]/', (string) $name ) || preg_match( '/[^A-Za-z0-9._-]/', (string) $value ) ) {
				continue;
			}
			$authority = str_replace( array( '{{' . $name . '}}', '{' . $name . '}' ), (string) $value, $authority );
		}

		return (string) wp_parse_url( 'https://' . $authority . '/', PHP_URL_HOST );
	}

	/**
	 * Whether the server attaches a credential of its own to upstream calls.
	 *
	 * @since  1.8.0
	 * @param  Server $server Owning server.
	 * @return bool
	 */
	private static function stores_upstream_credential( Server $server ): bool {
		$type = (string) ( $server->outbound_auth_type ?? '' );

		return '' !== $type && 'none' !== $type && ! empty( $server->outbound_auth_credentials );
	}

	/**
	 * Refuse a call that reaches a health API through a {{variable}} host.
	 *
	 * The cache, replay and call-log privacy rules decide from the saved
	 * endpoint URL, before and after the call. A host filled in at call time
	 * would slip past all of them, so a health request must come from a tool
	 * that names the health host itself.
	 *
	 * @since  1.8.0
	 * @param  Tool                 $tool    Tool being executed.
	 * @param  array<string, mixed> $request Resolved request (with 'url').
	 * @return void
	 * @throws \RuntimeException When the resolved URL is a health API but the saved one is not.
	 */
	private static function require_literal_health_host( Tool $tool, array $request ): void {
		if ( HealthData::is_health_url( (string) ( $request['url'] ?? '' ) ) && ! HealthData::is_health_tool( $tool ) ) {
			throw new \RuntimeException(
				__( 'Health data tools must name the Google health API host (such as health.googleapis.com or healthcare.googleapis.com) in the endpoint URL, not a {{variable}}, so GetMCP can keep their answers out of the cache and call log.', 'getmcp' )
			);
		}
	}
}
