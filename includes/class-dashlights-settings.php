<?php
/**
 * Settings screen: Settings → DashLights.
 *
 * @package DashLights
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores and renders the plugin's few settings.
 */
class DashLights_Settings {

	const OPTION = 'dashlights_settings';
	const PAGE   = 'dashlights';

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'after_first_save' ), 10, 2 );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'after_save' ), 10, 2 );
		add_action( 'admin_post_dashlights_check_now', array( __CLASS__, 'handle_check_now' ) );
		add_action( 'admin_post_dashlights_test_email', array( __CLASS__, 'handle_test_email' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DASHLIGHTS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'recipient'     => '',
			'reminders'     => 1,
			'domain_lookup' => 0,
			'domain_date'   => '',
		);
	}

	/**
	 * Current settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * Where reminder emails go.
	 *
	 * @return string
	 */
	public static function recipient() {
		$settings = self::get();
		return is_email( $settings['recipient'] ) ? $settings['recipient'] : get_option( 'admin_email' );
	}

	/**
	 * Adds the page under Settings.
	 */
	public static function add_page() {
		add_options_page(
			__( 'DashLights', 'dashlights' ),
			__( 'DashLights', 'dashlights' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Adds a Settings link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'dashlights' ) . '</a>' );
		return $links;
	}

	/**
	 * Registers the setting and its fields.
	 */
	public static function register() {
		register_setting(
			self::PAGE,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);

		add_settings_section( 'dashlights_main', '', '__return_false', self::PAGE );

		add_settings_field( 'dashlights_recipient', __( 'Send reminders to', 'dashlights' ), array( __CLASS__, 'field_recipient' ), self::PAGE, 'dashlights_main', array( 'label_for' => 'dashlights_recipient' ) );
		add_settings_field( 'dashlights_reminders', __( 'Reminder emails', 'dashlights' ), array( __CLASS__, 'field_reminders' ), self::PAGE, 'dashlights_main', array( 'label_for' => 'dashlights_reminders' ) );
		add_settings_field( 'dashlights_domain_lookup', __( 'Domain renewal lookup', 'dashlights' ), array( __CLASS__, 'field_domain_lookup' ), self::PAGE, 'dashlights_main', array( 'label_for' => 'dashlights_domain_lookup' ) );
		add_settings_field( 'dashlights_domain_date', __( 'Domain renewal date (optional)', 'dashlights' ), array( __CLASS__, 'field_domain_date' ), self::PAGE, 'dashlights_main', array( 'label_for' => 'dashlights_domain_date' ) );
	}

	/**
	 * Cleans submitted values.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = self::defaults();

		$email = isset( $input['recipient'] ) ? sanitize_email( $input['recipient'] ) : '';
		if ( '' !== $email && ! is_email( $email ) ) {
			add_settings_error( self::OPTION, 'dashlights_bad_email', __( "That email address doesn't look right, so reminders will go to the site's admin email.", 'dashlights' ) );
			$email = '';
		}
		$clean['recipient'] = $email;

		$clean['reminders'] = empty( $input['reminders'] ) ? 0 : 1;

		$clean['domain_lookup'] = empty( $input['domain_lookup'] ) ? 0 : 1;

		$date = isset( $input['domain_date'] ) ? sanitize_text_field( $input['domain_date'] ) : '';
		if ( '' !== $date ) {
			$parsed = DateTime::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );
			if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
				add_settings_error( self::OPTION, 'dashlights_bad_date', __( "That renewal date doesn't look right, so it wasn't saved.", 'dashlights' ) );
				$date = '';
			}
		}
		$clean['domain_date'] = $date;

		return $clean;
	}

	/**
	 * Runs every check after the settings are saved for the first time. On a new install the option doesn't
	 * exist yet, so WordPress adds it instead of updating it, and only this hook fires.
	 */
	public static function after_first_save() {
		DashLights_Checks::refresh();
	}

	/**
	 * Runs every check after any settings change, so the widget reflects it right away. WordPress only calls
	 * this when the saved value actually changed. The registry is only contacted if the domain lookup is on.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $new_value New value.
	 */
	public static function after_save( $old_value, $new_value ) {
		if ( $old_value !== $new_value ) {
			DashLights_Checks::refresh();
		}
	}

	/**
	 * Runs every check when someone clicks "Check now".
	 */
	public static function handle_check_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'dashlights' ), 403 );
		}
		check_admin_referer( 'dashlights_check_now' );

		DashLights_Checks::refresh();

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/**
	 * Sends a test email to the reminder address, so the owner knows reminders will arrive.
	 */
	public static function handle_test_email() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'dashlights' ), 403 );
		}
		check_admin_referer( 'dashlights_test_email' );

		$to   = self::recipient();
		$site = DashLights_Checks::site_host();
		/* translators: %s: site address */
		$subject = sprintf( __( 'DashLights test email from %s', 'dashlights' ), $site );
		$body    = sprintf(
			/* translators: 1: site address, 2: settings page address */
			__( "This is a test from DashLights on %1\$s.\n\nIf you're reading this, reminder emails will reach you at this address.\n\nChange where reminders go: %2\$s", 'dashlights' ),
			$site,
			admin_url( 'options-general.php?page=' . self::PAGE )
		);

		$sent = wp_mail( $to, $subject, $body );

		// Shown once on the settings page after the redirect.
		set_transient(
			'dashlights_test_email_' . get_current_user_id(),
			array(
				'sent' => (bool) $sent,
				'to'   => $to,
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Shows the result of the last test email, once.
	 */
	public static function test_email_notice() {
		$key    = 'dashlights_test_email_' . get_current_user_id();
		$result = get_transient( $key );
		if ( ! is_array( $result ) ) {
			return;
		}
		delete_transient( $key );

		if ( ! empty( $result['sent'] ) ) {
			$class = 'notice-success';
			/* translators: %s: email address */
			$text = sprintf( __( "Test email sent to %s. If it hasn't arrived in a few minutes, check your spam folder. If it's not there either, this site may need an email-sending plugin to deliver mail reliably.", 'dashlights' ), $result['to'] );
		} else {
			$class = 'notice-error';
			/* translators: %s: email address */
			$text = sprintf( __( "WordPress couldn't send the test email to %s. Reminder emails won't arrive until this site can send mail. An email-sending plugin, or your host, can usually fix this.", 'dashlights' ), $result['to'] );
		}
		printf( '<div class="notice %1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $text ) );
	}

	/**
	 * The "Send a test email" button, as its own small form.
	 */
	public static function test_email_button() {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dashlights-test-email">
			<input type="hidden" name="action" value="dashlights_test_email" />
			<?php wp_nonce_field( 'dashlights_test_email' ); ?>
			<button type="submit" class="button button-secondary"><?php esc_html_e( 'Send a test email', 'dashlights' ); ?></button>
		</form>
		<?php
	}

	/**
	 * The "Check now" button, as its own small form.
	 *
	 * @param string $button_class Button class.
	 */
	public static function check_now_button( $button_class = 'button' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dashlights-check-now">
			<input type="hidden" name="action" value="dashlights_check_now" />
			<?php wp_nonce_field( 'dashlights_check_now' ); ?>
			<button type="submit" class="<?php echo esc_attr( $button_class ); ?>"><?php esc_html_e( 'Check now', 'dashlights' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Recipient field.
	 */
	public static function field_recipient() {
		$settings = self::get();
		printf(
			'<input type="email" id="dashlights_recipient" name="%1$s[recipient]" value="%2$s" class="regular-text" placeholder="%3$s" />',
			esc_attr( self::OPTION ),
			esc_attr( $settings['recipient'] ),
			esc_attr( get_option( 'admin_email' ) )
		);
		echo '<p class="description">' . esc_html__( "Leave blank to use the site's admin email.", 'dashlights' ) . '</p>';
	}

	/**
	 * Reminders on/off field.
	 */
	public static function field_reminders() {
		$settings = self::get();
		printf(
			'<label><input type="checkbox" id="dashlights_reminders" name="%1$s[reminders]" value="1" %2$s /> %3$s</label>',
			esc_attr( self::OPTION ),
			checked( 1, (int) $settings['reminders'], false ),
			esc_html__( 'Email me before my domain or security certificate expires', 'dashlights' )
		);
	}

	/**
	 * Domain lookup opt-in field. Off by default: nothing is sent anywhere until the owner turns it on.
	 */
	public static function field_domain_lookup() {
		$settings = self::get();
		printf(
			'<label><input type="checkbox" id="dashlights_domain_lookup" name="%1$s[domain_lookup]" value="1" %2$s /> %3$s</label>',
			esc_attr( self::OPTION ),
			checked( 1, (int) $settings['domain_lookup'], false ),
			esc_html__( 'Look up my domain\'s renewal date once a day', 'dashlights' )
		);
		echo '<p class="description">' . esc_html__( "Off until you turn it on. When on, DashLights asks your domain registry for the renewal date, using the public lookup service listed by IANA. Only your domain name is sent. Like any web request, the registry can see your site's server address.", 'dashlights' ) . '</p>';
	}

	/**
	 * Manual domain date field.
	 */
	public static function field_domain_date() {
		$settings = self::get();
		printf(
			'<input type="date" id="dashlights_domain_date" name="%1$s[domain_date]" value="%2$s" />',
			esc_attr( self::OPTION ),
			esc_attr( $settings['domain_date'] )
		);
		echo '<p class="description">' . esc_html__( "Use this instead of the lookup, or if the lookup can't find your date. Find it in your domain registrar account.", 'dashlights' ) . '</p>';
	}

	/**
	 * Renders the page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap dashlights-settings">
			<h1><?php esc_html_e( 'DashLights', 'dashlights' ); ?></h1>
			<?php self::test_email_notice(); ?>
			<form method="post" action="options.php">
				<?php
				settings_fields( self::PAGE );
				do_settings_sections( self::PAGE );
				submit_button();
				?>
			</form>
			<hr />
			<p>
				<?php
				/* translators: %s: email address */
				printf( esc_html__( 'Make sure reminder emails reach %s:', 'dashlights' ), '<strong>' . esc_html( self::recipient() ) . '</strong>' );
				?>
			</p>
			<?php self::test_email_button(); ?>
			<hr />
			<p><?php esc_html_e( 'DashLights checks your site once a day. Run the checks again now:', 'dashlights' ); ?></p>
			<?php self::check_now_button( 'button button-secondary' ); ?>
		</div>
		<?php
	}
}
