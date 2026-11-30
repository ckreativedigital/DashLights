<?php
/**
 * The four checks, their stored results, and the plain-English messages for each.
 *
 * @package DashLights
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs the checks and turns results into messages.
 */
class DashLights_Checks {

	const GOOD     = 'good';
	const WARNING  = 'warning';
	const CRITICAL = 'critical';
	const UNKNOWN  = 'unknown';

	const DATA_OPTION   = 'dashlights_data';
	const BOOTSTRAP_KEY = 'dashlights_rdap_bootstrap';
	const BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';

	const SNAPSHOT_OPTION = 'snapshot_latest_backup';

	/**
	 * Whether an updates re-check is already queued for the end of this request.
	 *
	 * @var bool
	 */
	protected static $updates_queued = false;

	/**
	 * Registers hooks that keep the Updates light current. Runs on every request, so background
	 * (automatic) updates are caught too.
	 */
	public static function init() {
		// After a plugin, theme, or WordPress update, whether clicked or automatic.
		add_action( 'upgrader_process_complete', array( __CLASS__, 'queue_updates_refresh' ) );
		// After WordPress refreshes its list of available updates.
		add_action( 'set_site_transient_update_plugins', array( __CLASS__, 'queue_updates_refresh' ) );
		add_action( 'set_site_transient_update_themes', array( __CLASS__, 'queue_updates_refresh' ) );
		add_action( 'set_site_transient_update_core', array( __CLASS__, 'queue_updates_refresh' ) );
		// After a plugin or theme is deleted (its waiting update goes away with it).
		add_action( 'deleted_plugin', array( __CLASS__, 'queue_updates_refresh' ) );
		add_action( 'deleted_theme', array( __CLASS__, 'queue_updates_refresh' ) );

		// Snapshot (WPMU DEV) saves the ID of each new backup here, but no date. Note when it changes.
		add_action( 'add_option_' . self::SNAPSHOT_OPTION, array( __CLASS__, 'snapshot_backup_added' ), 10, 2 );
		add_action( 'update_option_' . self::SNAPSHOT_OPTION, array( __CLASS__, 'snapshot_backup_updated' ), 10, 2 );
	}

	/**
	 * Snapshot saved its first backup ID.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New backup ID.
	 */
	public static function snapshot_backup_added( $option, $value ) {
		self::record_snapshot_backup( $value, time() );
	}

	/**
	 * Snapshot saved a new backup ID, so a backup just ran.
	 *
	 * @param mixed $old_value Previous backup ID.
	 * @param mixed $value     New backup ID.
	 */
	public static function snapshot_backup_updated( $old_value, $value ) {
		if ( $old_value !== $value ) {
			self::record_snapshot_backup( $value, time() );
		}
	}

	/**
	 * Stores the latest Snapshot backup ID with the time DashLights saw it, then refreshes the Backups light.
	 *
	 * @param mixed    $id   Backup ID.
	 * @param int|null $time When it ran, or null if unknown (first time DashLights sees it).
	 */
	public static function record_snapshot_backup( $id, $time ) {
		if ( ! is_string( $id ) || '' === $id ) {
			return;
		}
		$data             = self::data();
		$data['snapshot'] = array(
			'id'   => $id,
			'time' => null === $time ? null : (int) $time,
		);
		self::save( $data );
		self::queue_backups_refresh();
	}

	/**
	 * Whether a backups re-check is already queued for the end of this request.
	 *
	 * @var bool
	 */
	protected static $backups_queued = false;

	/**
	 * Queues one backups re-check for the end of the request. Local only.
	 */
	public static function queue_backups_refresh() {
		if ( ! self::$backups_queued ) {
			self::$backups_queued = true;
			add_action( 'shutdown', array( __CLASS__, 'refresh_backups' ) );
		}
	}

	/**
	 * Re-runs only the backups check.
	 */
	public static function refresh_backups() {
		self::refresh( array( 'backups' ) );
	}

	/**
	 * Queues one updates re-check for the end of the request, after WordPress has finished clearing its
	 * caches. Several updates in one request still trigger only one re-check. Local only: no outside requests.
	 */
	public static function queue_updates_refresh() {
		if ( ! self::$updates_queued ) {
			self::$updates_queued = true;
			add_action( 'shutdown', array( __CLASS__, 'refresh_updates' ) );
		}
	}

	/**
	 * Re-runs only the updates check.
	 */
	public static function refresh_updates() {
		self::refresh( array( 'updates' ) );
	}

	/**
	 * Check keys in display order.
	 *
	 * @return string[]
	 */
	public static function keys() {
		return array( 'domain', 'ssl', 'updates', 'backups' );
	}

	/**
	 * Stored data: results, last run time, sent reminders.
	 *
	 * @return array
	 */
	public static function data() {
		$data = get_option( self::DATA_OPTION, array() );
		return wp_parse_args(
			is_array( $data ) ? $data : array(),
			array(
				'results' => array(),
				'checked' => 0,
				'sent'    => array(),
			)
		);
	}

	/**
	 * Saves stored data.
	 *
	 * @param array $data Data to save.
	 */
	public static function save( $data ) {
		update_option( self::DATA_OPTION, $data, false );
	}

	/**
	 * Runs some or all checks and stores the results.
	 *
	 * @param string[]|null $only Check keys to run, or null for all.
	 * @return array Results keyed by check.
	 */
	public static function refresh( $only = null ) {
		$keys    = null === $only ? self::keys() : array_intersect( self::keys(), (array) $only );
		$results = array();

		foreach ( $keys as $key ) {
			$result = call_user_func( array( __CLASS__, 'check_' . $key ) );
			// Null means the check has no reliable data right now; keep the last result.
			if ( null !== $result ) {
				$results[ $key ] = $result;
			}
		}

		// Read stored data after the checks, since a check may save its own notes (the backups check does).
		$data = self::data();
		foreach ( $results as $key => $result ) {
			$data['results'][ $key ] = $result;
		}

		if ( null === $only ) {
			$data['checked'] = time();
		}

		self::save( $data );
		return $data['results'];
	}

	/**
	 * Worst status across the checks. Unknown results don't count against the site.
	 *
	 * @param array $results Results keyed by check.
	 * @return string
	 */
	public static function overall( $results ) {
		$rank  = array(
			self::GOOD     => 1,
			self::WARNING  => 2,
			self::CRITICAL => 3,
		);
		$worst = self::UNKNOWN;
		$level = 0;
		foreach ( $results as $result ) {
			$status = isset( $result['status'] ) ? $result['status'] : self::UNKNOWN;
			if ( isset( $rank[ $status ] ) && $rank[ $status ] > $level ) {
				$level = $rank[ $status ];
				$worst = $status;
			}
		}
		return $worst;
	}

	/**
	 * Days from now until a timestamp, rounded up, so "5 hours left" counts as 1 day. Zero or less once it has passed.
	 *
	 * @param int $timestamp Unix time.
	 * @return int
	 */
	public static function days_until( $timestamp ) {
		$seconds = (int) $timestamp - time();
		return $seconds > 0 ? (int) ceil( $seconds / DAY_IN_SECONDS ) : (int) floor( $seconds / DAY_IN_SECONDS );
	}

	/**
	 * The site's host name, without "www.".
	 *
	 * @return string
	 */
	public static function site_host() {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return $host;
	}

	/**
	 * True for hosts with no public registration to look up.
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	public static function is_local_host( $host ) {
		if ( '' === $host || false === strpos( $host, '.' ) || filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		$tld = substr( strrchr( $host, '.' ), 1 );
		return in_array( $tld, array( 'local', 'localhost', 'test', 'example', 'invalid', 'internal', 'lan', 'home' ), true );
	}

	// Domain renewal.

	/**
	 * Domain renewal check.
	 *
	 * @return array
	 */
	public static function check_domain() {
		$host = self::site_host();

		if ( self::is_local_host( $host ) ) {
			return array(
				'status' => self::UNKNOWN,
				'reason' => 'local',
			);
		}

		$settings = DashLights_Settings::get();

		// The registry lookup only runs if the owner has turned it on in settings.
		if ( ! empty( $settings['domain_lookup'] ) ) {
			$lookup = self::rdap_expiration( $host );
			if ( $lookup ) {
				$graded = self::grade_domain( $lookup['expires'], 'lookup', $lookup['domain'] );
				if ( '' !== $lookup['registrar'] ) {
					$graded['registrar'] = $lookup['registrar'];
				}
				return $graded;
			}
		}

		if ( '' !== $settings['domain_date'] ) {
			$manual = strtotime( $settings['domain_date'] . ' 23:59:59 UTC' );
			if ( $manual ) {
				return self::grade_domain( $manual, 'manual', $host );
			}
		}

		if ( empty( $settings['domain_lookup'] ) ) {
			return array(
				'status' => self::UNKNOWN,
				'reason' => 'lookup_off',
				'domain' => $host,
			);
		}

		return array(
			'status' => self::UNKNOWN,
			'reason' => 'not_found',
			'domain' => $host,
		);
	}

	/**
	 * Turns an expiration date into a status.
	 *
	 * @param int    $expires Unix time.
	 * @param string $source  'lookup' or 'manual'.
	 * @param string $domain  Domain name.
	 * @return array
	 */
	protected static function grade_domain( $expires, $source, $domain ) {
		$days = self::days_until( $expires );

		if ( 'manual' === $source && $expires <= time() ) {
			// A manual date that has passed is usually just out of date, not an expired domain.
			return array(
				'status'  => self::WARNING,
				'reason'  => 'manual_passed',
				'expires' => $expires,
				'source'  => $source,
				'domain'  => $domain,
			);
		}

		if ( $days > 60 ) {
			$status = self::GOOD;
		} elseif ( $days > 14 ) {
			$status = self::WARNING;
		} else {
			$status = self::CRITICAL;
		}

		return array(
			'status'  => $status,
			'expires' => $expires,
			'source'  => $source,
			'domain'  => $domain,
		);
	}

	/**
	 * Looks up a domain's expiration date through RDAP.
	 *
	 * @param string $host Host name.
	 * @return array|null { expires: int, domain: string, registrar: string } or null.
	 */
	public static function rdap_expiration( $host ) {
		$labels = explode( '.', $host );
		$tld    = end( $labels );
		$base   = self::rdap_server( $tld );
		if ( ! $base ) {
			return null;
		}

		// Try the last two labels (business.com), then three (business.co.uk).
		$candidates = array( implode( '.', array_slice( $labels, -2 ) ) );
		if ( count( $labels ) >= 3 ) {
			$candidates[] = implode( '.', array_slice( $labels, -3 ) );
		}

		foreach ( $candidates as $name ) {
			$response = wp_remote_get(
				trailingslashit( $base ) . 'domain/' . rawurlencode( $name ),
				array(
					'timeout' => 10,
					'headers' => array( 'Accept' => 'application/rdap+json, application/json' ),
				)
			);
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				continue;
			}
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( empty( $body['events'] ) || ! is_array( $body['events'] ) ) {
				continue;
			}
			foreach ( $body['events'] as $event ) {
				if ( isset( $event['eventAction'], $event['eventDate'] ) && 'expiration' === $event['eventAction'] ) {
					$time = strtotime( $event['eventDate'] );
					if ( $time ) {
						return array(
							'expires'   => $time,
							'domain'    => $name,
							'registrar' => self::rdap_registrar( $body ),
						);
					}
				}
			}
		}

		return null;
	}

	/**
	 * Reads the registrar's name from an RDAP response: the entity with the "registrar" role, its vCard "fn".
	 *
	 * @param array $body Decoded RDAP response.
	 * @return string Registrar name, or '' if not found.
	 */
	public static function rdap_registrar( $body ) {
		if ( empty( $body['entities'] ) || ! is_array( $body['entities'] ) ) {
			return '';
		}
		foreach ( $body['entities'] as $entity ) {
			if ( ! is_array( $entity ) || empty( $entity['roles'] ) || ! in_array( 'registrar', (array) $entity['roles'], true ) ) {
				continue;
			}
			if ( isset( $entity['vcardArray'][1] ) && is_array( $entity['vcardArray'][1] ) ) {
				foreach ( $entity['vcardArray'][1] as $field ) {
					if ( is_array( $field ) && isset( $field[0], $field[3] ) && 'fn' === $field[0] && is_string( $field[3] ) ) {
						$name = trim( sanitize_text_field( $field[3] ) );
						return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100 ) : substr( $name, 0, 100 );
					}
				}
			}
		}
		return '';
	}

	/**
	 * Finds the registry's RDAP server for a top-level domain, using IANA's bootstrap file.
	 *
	 * @param string $tld Top-level domain, e.g. "com".
	 * @return string|null Base URL.
	 */
	public static function rdap_server( $tld ) {
		$map = get_transient( self::BOOTSTRAP_KEY );

		if ( ! is_array( $map ) ) {
			$map      = array();
			$response = wp_remote_get( self::BOOTSTRAP_URL, array( 'timeout' => 10 ) );
			if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$json = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( ! empty( $json['services'] ) && is_array( $json['services'] ) ) {
					foreach ( $json['services'] as $service ) {
						if ( ! isset( $service[0], $service[1] ) || ! is_array( $service[0] ) || ! is_array( $service[1] ) ) {
							continue;
						}
						$url = '';
						foreach ( $service[1] as $candidate ) {
							if ( 0 === strpos( $candidate, 'https://' ) ) {
								$url = $candidate;
								break;
							}
						}
						if ( '' === $url ) {
							continue;
						}
						foreach ( $service[0] as $suffix ) {
							$map[ strtolower( $suffix ) ] = $url;
						}
					}
				}
			}
			// Cache a good file for 30 days; retry a failed download in an hour.
			set_transient( self::BOOTSTRAP_KEY, $map, $map ? 30 * DAY_IN_SECONDS : HOUR_IN_SECONDS );
		}

		$tld = strtolower( $tld );
		return isset( $map[ $tld ] ) ? $map[ $tld ] : null;
	}

	// Security certificate.

	/**
	 * Security certificate check.
	 *
	 * @return array
	 */
	public static function check_ssl() {
		$url  = home_url();
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return array(
				'status' => self::CRITICAL,
				'reason' => 'no_https',
			);
		}

		if ( '' === $host || ! function_exists( 'openssl_x509_parse' ) || ! function_exists( 'stream_socket_client' ) ) {
			return array(
				'status' => self::UNKNOWN,
				'reason' => 'unreadable',
			);
		}

		$port    = wp_parse_url( $url, PHP_URL_PORT );
		$port    = $port ? (int) $port : 443;
		$context = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					// Read the certificate even if it's expired, so we can report that.
					'verify_peer'       => false,
					'verify_peer_name'  => false,
					'SNI_enabled'       => true,
					'peer_name'         => $host,
				),
			)
		);

		$errno  = 0;
		$errstr = '';

		// A blocked or failed connection is an expected outcome, reported as "couldn't check", so its PHP warning
		// is caught here instead of reaching the error log.
		set_error_handler( array( __CLASS__, 'ignore_connection_warning' ), E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- scoped to this one call and restored right after.
		$client = stream_socket_client( 'ssl://' . $host . ':' . $port, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context );
		restore_error_handler();

		if ( ! $client ) {
			return array(
				'status' => self::UNKNOWN,
				'reason' => 'unreadable',
			);
		}

		$params = stream_context_get_params( $client );
		fclose( $client ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing a network socket, not a file.

		$cert = isset( $params['options']['ssl']['peer_certificate'] ) ? $params['options']['ssl']['peer_certificate'] : null;
		$info = $cert ? openssl_x509_parse( $cert ) : false;
		if ( ! $info || empty( $info['validTo_time_t'] ) ) {
			return array(
				'status' => self::UNKNOWN,
				'reason' => 'unreadable',
			);
		}

		$expires = (int) $info['validTo_time_t'];
		$days    = self::days_until( $expires );

		if ( $days > 14 ) {
			$status = self::GOOD;
		} elseif ( $days > 3 ) {
			$status = self::WARNING;
		} else {
			$status = self::CRITICAL;
		}

		return array(
			'status'  => $status,
			'expires' => $expires,
		);
	}

	/**
	 * Swallows the warning PHP raises when the certificate connection fails.
	 *
	 * @return bool
	 */
	public static function ignore_connection_warning() {
		return true;
	}

	// Updates.

	/**
	 * Waiting updates check. Reads WordPress's own update data directly, so it also works during the daily
	 * scheduled check, when no one is logged in.
	 *
	 * @return array
	 */
	public static function check_updates() {
		$plugins = get_site_transient( 'update_plugins' );
		$themes  = get_site_transient( 'update_themes' );
		$core    = get_site_transient( 'update_core' );

		// Right after an update, WordPress deletes its update list and rebuilds it on the next admin page load
		// or scheduled check. Until then, keep the last result rather than show an empty list as "all clear".
		// The rebuild fires a hook that re-runs this check.
		$stored = self::data();
		if ( ( ! is_object( $plugins ) || ! is_object( $themes ) || ! is_object( $core ) ) && ! empty( $stored['results']['updates'] ) ) {
			return null;
		}

		// WordPress's update list can lag a moment behind an update, so compare against what's installed.
		$plugin_count = 0;
		if ( is_object( $plugins ) && ! empty( $plugins->response ) && is_array( $plugins->response ) ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			wp_cache_delete( 'plugins', 'plugins' );
			$installed = get_plugins();
			foreach ( $plugins->response as $file => $update ) {
				$new = is_object( $update ) && isset( $update->new_version ) ? (string) $update->new_version : '';
				if ( isset( $installed[ $file ]['Version'] ) && '' !== $new && version_compare( $installed[ $file ]['Version'], $new, '<' ) ) {
					++$plugin_count;
				}
			}
		}

		$theme_count = 0;
		if ( is_object( $themes ) && ! empty( $themes->response ) && is_array( $themes->response ) ) {
			foreach ( $themes->response as $stylesheet => $update ) {
				$new   = is_array( $update ) && isset( $update['new_version'] ) ? (string) $update['new_version'] : '';
				$theme = wp_get_theme( $stylesheet );
				if ( '' !== $new && $theme->exists() && version_compare( (string) $theme->get( 'Version' ), $new, '<' ) ) {
					++$theme_count;
				}
			}
		}

		$core_waiting = false;
		if ( is_object( $core ) && ! empty( $core->updates ) && is_array( $core->updates ) ) {
			$current = (string) get_bloginfo( 'version' );
			foreach ( $core->updates as $update ) {
				if ( isset( $update->response, $update->current ) && 'upgrade' === $update->response && version_compare( $current, (string) $update->current, '<' ) ) {
					$core_waiting = true;
					break;
				}
			}
		}

		$total = $plugin_count + $theme_count;
		if ( $core_waiting || $total >= 5 ) {
			$status = self::CRITICAL;
		} elseif ( $total > 0 ) {
			$status = self::WARNING;
		} else {
			$status = self::GOOD;
		}

		return array(
			'status'  => $status,
			'plugins' => $plugin_count,
			'themes'  => $theme_count,
			'core'    => $core_waiting,
		);
	}


	// Backups.

	/**
	 * Most recent backup a known backup plugin reports.
	 *
	 * @return array
	 */
	public static function check_backups() {
		$found = array();

		// UpdraftPlus stores its last backup in this option. Verify against the current UpdraftPlus release.
		$updraft = get_option( 'updraft_last_backup' );
		if ( is_array( $updraft ) && ! empty( $updraft['backup_time'] ) ) {
			$found[] = array(
				'time'   => (int) $updraft['backup_time'],
				'source' => 'UpdraftPlus',
			);
		}

		// Snapshot (WPMU DEV) stores only the newest backup's ID, not its date. DashLights records the time it sees
		// a new ID (see init()). This daily comparison catches a change the hook missed, to within a day.
		$snapshot_pending = false;
		$snapshot_id      = get_option( self::SNAPSHOT_OPTION );
		if ( is_string( $snapshot_id ) && '' !== $snapshot_id ) {
			$data  = self::data();
			$known = isset( $data['snapshot'] ) && is_array( $data['snapshot'] ) ? $data['snapshot'] : array();
			if ( ! isset( $known['id'] ) ) {
				// First time DashLights sees Snapshot: a backup exists, but when it ran is unknown.
				$data['snapshot'] = array(
					'id'   => $snapshot_id,
					'time' => null,
				);
				self::save( $data );
				$known = $data['snapshot'];
			} elseif ( $known['id'] !== $snapshot_id ) {
				$data['snapshot'] = array(
					'id'   => $snapshot_id,
					'time' => time(),
				);
				self::save( $data );
				$known = $data['snapshot'];
			}
			if ( ! empty( $known['time'] ) ) {
				$found[] = array(
					'time'   => (int) $known['time'],
					'source' => 'Snapshot',
				);
			} else {
				$snapshot_pending = true;
			}
		}

		/**
		 * Lets other code report a backup DashLights can't see on its own.
		 *
		 * @param array $found List of [ 'time' => int, 'source' => string ].
		 */
		$found = apply_filters( 'dashlights_backups', $found );

		$latest = null;
		foreach ( (array) $found as $backup ) {
			if ( isset( $backup['time'], $backup['source'] ) && ( null === $latest || (int) $backup['time'] > $latest['time'] ) ) {
				$latest = array(
					'time'   => (int) $backup['time'],
					'source' => sanitize_text_field( $backup['source'] ),
				);
			}
		}

		if ( ! $latest ) {
			return array(
				'status' => self::UNKNOWN,
				'reason' => $snapshot_pending ? 'snapshot_pending' : 'none',
			);
		}

		$age = (int) floor( ( time() - $latest['time'] ) / DAY_IN_SECONDS );
		if ( $age <= 7 ) {
			$status = self::GOOD;
		} elseif ( $age <= 30 ) {
			$status = self::WARNING;
		} else {
			$status = self::CRITICAL;
		}

		return array(
			'status' => $status,
			'time'   => $latest['time'],
			'source' => $latest['source'],
		);
	}

	// Messages.

	/**
	 * Label for a check.
	 *
	 * @param string $key Check key.
	 * @return string
	 */
	public static function label( $key ) {
		$labels = array(
			'domain'  => __( 'Domain', 'dashlights' ),
			'ssl'     => __( 'Certificate', 'dashlights' ),
			'updates' => __( 'Updates', 'dashlights' ),
			'backups' => __( 'Backups', 'dashlights' ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
	}

	/**
	 * One-line summary for the overall status.
	 *
	 * @param string $status Overall status.
	 * @return string
	 */
	public static function summary( $status ) {
		switch ( $status ) {
			case self::GOOD:
				return __( 'Everything looks good.', 'dashlights' );
			case self::WARNING:
				return __( 'A few things need attention soon.', 'dashlights' );
			case self::CRITICAL:
				return __( 'Something needs attention now.', 'dashlights' );
			default:
				return __( "We couldn't check everything yet.", 'dashlights' );
		}
	}

	/**
	 * Formats a date in the site's date format.
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	protected static function format_date( $timestamp ) {
		return wp_date( get_option( 'date_format' ), $timestamp );
	}

	/**
	 * Message, and an optional link, for one result.
	 *
	 * @param string $key    Check key.
	 * @param array  $result Result.
	 * @return array { text: string, link: string, link_text: string }
	 */
	public static function message( $key, $result ) {
		$status   = isset( $result['status'] ) ? $result['status'] : self::UNKNOWN;
		$reason   = isset( $result['reason'] ) ? $result['reason'] : '';
		$settings = admin_url( 'options-general.php?page=' . DashLights_Settings::PAGE );
		$out      = array(
			'text'      => '',
			'link'      => '',
			'link_text' => '',
		);

		switch ( $key ) {
			case 'domain':
				if ( 'local' === $reason ) {
					$out['text'] = __( "This site isn't on a public domain yet, so there's nothing to look up.", 'dashlights' );
				} elseif ( 'lookup_off' === $reason ) {
					$out['text']      = __( 'Turn on the renewal lookup, or enter your renewal date, to track when your domain expires.', 'dashlights' );
					$out['link']      = $settings;
					$out['link_text'] = __( 'Set it up', 'dashlights' );
				} elseif ( self::UNKNOWN === $status ) {
					$out['text']      = __( "We couldn't find your domain's renewal date.", 'dashlights' );
					$out['link']      = $settings;
					$out['link_text'] = __( 'Add it in settings', 'dashlights' );
				} elseif ( 'manual_passed' === $reason ) {
					/* translators: %s: date */
					$out['text']      = sprintf( __( 'The renewal date you entered (%s) has passed. If you renewed, update it.', 'dashlights' ), self::format_date( $result['expires'] ) );
					$out['link']      = $settings;
					$out['link_text'] = __( 'Update the date', 'dashlights' );
				} else {
					$days = self::days_until( $result['expires'] );
					if ( self::GOOD === $status ) {
						/* translators: %s: date */
						$out['text'] = sprintf( __( 'Your domain renews on %s.', 'dashlights' ), self::format_date( $result['expires'] ) );
					} elseif ( (int) $result['expires'] <= time() ) {
						$out['text'] = __( 'Your domain has expired. Renew it right away, or your website and email will stop working.', 'dashlights' );
					} else {
						$out['text'] = sprintf(
							/* translators: %d: number of days */
							_n( "Your domain expires in %d day. If it's set to renew automatically, you're covered.", "Your domain expires in %d days. If it's set to renew automatically, you're covered.", $days, 'dashlights' ),
							$days
						);
					}
				}
				if ( ! empty( $result['registrar'] ) && '' !== $out['text'] ) {
					/* translators: %s: registrar company name, e.g. "GoDaddy.com, LLC" */
					$out['text'] .= ' ' . sprintf( __( 'Registered with %s.', 'dashlights' ), rtrim( $result['registrar'], '. ' ) );
				}
				break;

			case 'ssl':
				if ( 'no_https' === $reason ) {
					$out['text'] = __( "Your site isn't using a secure connection. Ask your host to turn on https.", 'dashlights' );
				} elseif ( self::UNKNOWN === $status ) {
					$out['text'] = __( "We couldn't read your security certificate. Your host may block this check.", 'dashlights' );
				} else {
					$days = self::days_until( $result['expires'] );
					if ( self::GOOD === $status ) {
						/* translators: %s: date */
						$out['text'] = sprintf( __( 'Your security certificate is good until %s.', 'dashlights' ), self::format_date( $result['expires'] ) );
					} elseif ( (int) $result['expires'] <= time() ) {
						$out['text'] = __( 'Your security certificate has expired, so visitors may see a warning. Contact your host.', 'dashlights' );
					} else {
						$out['text'] = sprintf(
							/* translators: %d: number of days */
							_n( "Your security certificate expires in %d day. It usually renews by itself. If it doesn't, contact your host.", "Your security certificate expires in %d days. It usually renews by itself. If it doesn't, contact your host.", $days, 'dashlights' ),
							$days
						);
					}
				}
				break;

			case 'updates':
				if ( self::GOOD === $status ) {
					$out['text'] = __( 'Everything is up to date.', 'dashlights' );
					break;
				}
				$parts = array();
				if ( ! empty( $result['core'] ) ) {
					$parts[] = __( 'WordPress', 'dashlights' );
				}
				if ( ! empty( $result['plugins'] ) ) {
					/* translators: %d: number of plugins */
					$parts[] = sprintf( _n( '%d plugin', '%d plugins', $result['plugins'], 'dashlights' ), $result['plugins'] );
				}
				if ( ! empty( $result['themes'] ) ) {
					/* translators: %d: number of themes */
					$parts[] = sprintf( _n( '%d theme', '%d themes', $result['themes'], 'dashlights' ), $result['themes'] );
				}
				/* translators: %s: list of what needs updating, e.g. "WordPress, 3 plugins" */
				$out['text'] = sprintf( __( 'Updates waiting: %s.', 'dashlights' ), implode( ', ', $parts ) );
				if ( current_user_can( 'update_plugins' ) ) {
					$out['link']      = admin_url( 'update-core.php' );
					$out['link_text'] = __( 'Update now', 'dashlights' );
				}
				break;

			case 'backups':
				if ( 'snapshot_pending' === $reason ) {
					$out['text'] = __( 'Snapshot is backing up this site. DashLights will show the date after its next backup.', 'dashlights' );
				} elseif ( self::UNKNOWN === $status ) {
					$out['text'] = __( "We can't see a backup plugin. Your host may back up your site, so check with them.", 'dashlights' );
				} else {
					$out['text'] = sprintf(
						/* translators: 1: time since the backup, e.g. "2 days", 2: backup plugin name */
						__( 'Last backup: %1$s ago, by %2$s.', 'dashlights' ),
						human_time_diff( $result['time'] ),
						$result['source']
					);
				}
				break;
		}

		return $out;
	}
}
