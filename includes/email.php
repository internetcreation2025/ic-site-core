<?php
/**
 * Sends all WordPress email (including website enquiries) through Brevo's SMTP relay,
 * so it is authenticated and doesn't land in spam.
 *
 * Settings > Email (Brevo): SMTP login, SMTP key, "from" address, and a test button.
 * The login and key can instead be set in wp-config.php (IC_CORE_SMTP_LOGIN, IC_CORE_SMTP_KEY), which win.
 * The key is stored but never shown again in the admin screen.
 */

defined( 'ABSPATH' ) || exit;

const IC_CORE_SMTP_HOST   = 'smtp-relay.brevo.com';
const IC_CORE_SMTP_PORT   = 587;
const IC_CORE_SMTP_OPTION = 'ic_core_smtp';

/** Current settings, with wp-config.php constants taking priority. */
function ic_core_smtp_settings() {
	$saved = get_option( IC_CORE_SMTP_OPTION, array() );
	$saved = is_array( $saved ) ? $saved : array();
	return array(
		'login'      => (string) ic_core_setting( 'SMTP_LOGIN', $saved['login'] ?? '' ),
		'key'        => (string) ic_core_setting( 'SMTP_KEY', $saved['key'] ?? '' ),
		'from_email' => $saved['from_email'] ?? '',
		'from_name'  => $saved['from_name'] ?? get_bloginfo( 'name' ) . ' website',
	);
}

function ic_core_smtp_ready() {
	$s = ic_core_smtp_settings();
	return '' !== $s['login'] && '' !== $s['key'] && is_email( $s['from_email'] );
}

/* ---------------------------------------------------------------- sending */

add_action( 'phpmailer_init', 'ic_core_smtp_configure' );
function ic_core_smtp_configure( $phpmailer ) {
	if ( ! ic_core_smtp_ready() ) {
		return; // not set up yet: WordPress uses the server's own mail
	}
	$s = ic_core_smtp_settings();
	$phpmailer->isSMTP();
	$phpmailer->Host       = IC_CORE_SMTP_HOST;
	$phpmailer->Port       = IC_CORE_SMTP_PORT;
	$phpmailer->SMTPSecure = 'tls';
	$phpmailer->SMTPAuth   = true;
	$phpmailer->Username   = $s['login'];
	$phpmailer->Password   = $s['key'];
	$phpmailer->setFrom( $s['from_email'], $s['from_name'], false );
}

add_filter( 'wp_mail_from', 'ic_core_smtp_from_email' );
function ic_core_smtp_from_email( $email ) {
	return ic_core_smtp_ready() ? ic_core_smtp_settings()['from_email'] : $email;
}

add_filter( 'wp_mail_from_name', 'ic_core_smtp_from_name' );
function ic_core_smtp_from_name( $name ) {
	return ic_core_smtp_ready() ? ic_core_smtp_settings()['from_name'] : $name;
}

/* ---------------------------------------------------------------- admin screen */

add_action( 'admin_menu', 'ic_core_smtp_menu' );
function ic_core_smtp_menu() {
	add_options_page( 'Email (Brevo)', 'Email (Brevo)', 'manage_options', 'ic-core-email', 'ic_core_smtp_page' );
}

add_action( 'admin_post_ic_core_smtp_save', 'ic_core_smtp_save' );
function ic_core_smtp_save() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'ic_core_smtp_save' );

	$saved = get_option( IC_CORE_SMTP_OPTION, array() );
	$saved = is_array( $saved ) ? $saved : array();
	$saved['login']      = sanitize_text_field( wp_unslash( $_POST['login'] ?? '' ) );
	$saved['from_email'] = sanitize_email( wp_unslash( $_POST['from_email'] ?? '' ) );
	$saved['from_name']  = sanitize_text_field( wp_unslash( $_POST['from_name'] ?? '' ) );
	$new_key             = trim( (string) wp_unslash( $_POST['key'] ?? '' ) );
	if ( '' !== $new_key ) {
		$saved['key'] = $new_key; // blank means "keep the saved key"
	}
	update_option( IC_CORE_SMTP_OPTION, $saved, false );
	ic_core_log( 'email settings saved' );
	wp_safe_redirect( admin_url( 'options-general.php?page=ic-core-email&saved=1' ) );
	exit;
}

add_action( 'admin_post_ic_core_smtp_test', 'ic_core_smtp_test' );
function ic_core_smtp_test() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.' );
	}
	check_admin_referer( 'ic_core_smtp_test' );

	$to    = sanitize_email( wp_unslash( $_POST['to'] ?? '' ) );
	$error = '';
	add_action(
		'wp_mail_failed',
		function ( $wp_error ) use ( &$error ) {
			$error = $wp_error->get_error_message();
		}
	);
	$sent = is_email( $to ) && wp_mail( $to, 'Test email from the ' . get_bloginfo( 'name' ) . ' website', "This is a test.\n\nIf you can read this, website emails (including enquiries) are being sent through Brevo." );
	ic_core_log( 'test email to ' . ( $to ? $to : '(none)' ) . ': ' . ( $sent ? 'sent' : 'failed ' . $error ) );

	set_transient( 'ic_core_smtp_test_result', $sent ? 'Sent. Check the inbox (and spam folder) of ' . $to . '.' : 'Not sent: ' . ( $error ? $error : 'enter a valid email address.' ), 60 );
	wp_safe_redirect( admin_url( 'options-general.php?page=ic-core-email&tested=' . ( $sent ? '1' : '0' ) ) );
	exit;
}

function ic_core_smtp_page() {
	$s         = ic_core_smtp_settings();
	$has_key   = '' !== $s['key'];
	$in_config = '' !== (string) ic_core_setting( 'SMTP_KEY' );
	$result    = get_transient( 'ic_core_smtp_test_result' );
	delete_transient( 'ic_core_smtp_test_result' );
	?>
	<div class="wrap">
		<h1>Email (Brevo)</h1>
		<p>Website emails, including new enquiries, are sent through <a href="https://www.brevo.com/" target="_blank" rel="noopener">Brevo</a> so they reach the inbox, not spam.</p>

		<?php if ( isset( $_GET['saved'] ) ) : ?>
			<div class="notice notice-success"><p>Settings saved.</p></div>
		<?php endif; ?>
		<?php if ( $result ) : ?>
			<div class="notice <?php echo isset( $_GET['tested'] ) && '1' === $_GET['tested'] ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html( $result ); ?></p></div>
		<?php endif; ?>

		<p><strong>Status:</strong>
			<?php echo ic_core_smtp_ready() ? '<span style="color:#1d5b3a">Sending through Brevo.</span>' : '<span style="color:#8a5a00">Not set up yet: emails use the hosting server\'s own mail.</span>'; ?>
		</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ic_core_smtp_save">
			<?php wp_nonce_field( 'ic_core_smtp_save' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="login">SMTP login</label></th>
					<td><input name="login" id="login" type="text" class="regular-text" value="<?php echo esc_attr( $s['login'] ); ?>" autocomplete="off">
					<p class="description">In Brevo: Settings &gt; SMTP &amp; API &gt; SMTP tab. Looks like <code>123abc@smtp-brevo.com</code>.</p></td>
				</tr>
				<tr>
					<th scope="row"><label for="key">SMTP key</label></th>
					<td><input name="key" id="key" type="password" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo $has_key ? 'Saved (leave empty to keep it)' : ''; ?>" <?php disabled( $in_config ); ?>>
					<p class="description"><?php echo $in_config ? 'Set in wp-config.php.' : 'In Brevo: Settings &gt; SMTP &amp; API &gt; SMTP tab &gt; Generate a new SMTP key. It is never shown again here.'; ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="from_email">Send from</label></th>
					<td><input name="from_email" id="from_email" type="email" class="regular-text" value="<?php echo esc_attr( $s['from_email'] ); ?>" placeholder="website@<?php echo esc_attr( wp_parse_url( home_url(), PHP_URL_HOST ) ); ?>">
					<p class="description">An address on the client's own domain. The domain must be authenticated in Brevo (Senders, domains &amp; dedicated IPs &gt; Domains).</p></td>
				</tr>
				<tr>
					<th scope="row"><label for="from_name">From name</label></th>
					<td><input name="from_name" id="from_name" type="text" class="regular-text" value="<?php echo esc_attr( $s['from_name'] ); ?>"></td>
				</tr>
			</table>
			<?php submit_button( 'Save settings' ); ?>
		</form>

		<h2>Send a test email</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ic_core_smtp_test">
			<?php wp_nonce_field( 'ic_core_smtp_test' ); ?>
			<input name="to" type="email" class="regular-text" placeholder="you@example.com" required>
			<?php submit_button( 'Send test', 'secondary', 'submit', false ); ?>
		</form>
	</div>
	<?php
}
