<?php
/**
 * Velo Nieuwsbrief → Templates: add, edit, copy, delete and pick the default template.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Templates_Page {

	const CAP  = 'manage_options';
	const SLUG = 'mcc-templates';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_mcc_template', array( $this, 'handle' ) );
	}

	public function menu() {
		add_submenu_page( 'mcc-compose', __( 'Newsletter templates', 'mc-composer' ), __( 'Templates', 'mc-composer' ), self::CAP, self::SLUG, array( $this, 'page' ) );
	}

	public function assets( $hook ) {
		if ( false === strpos( $hook, self::SLUG ) ) {
			return;
		}
		$cm = wp_enqueue_code_editor( array( 'type' => 'text/html' ) );
		if ( $cm ) {
			$cm['codemirror']['readOnly'] = false;
			wp_add_inline_script( 'code-editor', 'jQuery(function(){var t=document.getElementById("mcc_tpl_html");if(t){var ro=t.hasAttribute("readonly");var s=' . wp_json_encode( $cm ) . ';s.codemirror.readOnly=ro;wp.codeEditor.initialize(t,s);}});' );
		}
	}

	private function url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	/* ---------------- screens ---------------- */

	public function page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$edit = isset( $_GET['edit'] ) ? sanitize_key( $_GET['edit'] ) : '';
		$copy = isset( $_GET['copy'] ) ? sanitize_key( $_GET['copy'] ) : '';
		$new  = isset( $_GET['new'] );
		// phpcs:enable

		echo '<div class="wrap mcc-wrap">';
		$this->notice();

		if ( $edit || $copy || $new ) {
			$this->edit_screen( $edit, $copy );
		} else {
			$this->list_screen();
		}
		echo '</div>';
	}

	private function notice() {
		$key = 'mcc_tpl_notice_' . get_current_user_id();
		$n   = get_transient( $key );
		if ( $n ) {
			delete_transient( $key );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $n['type'] ), esc_html( $n['msg'] ) );
		}
	}

	private function list_screen() {
		$all     = mcc_get_templates();
		$default = mcc_default_template_id();
		?>
		<h1 class="wp-heading-inline"><?php esc_html_e( 'Templates', 'mc-composer' ); ?></h1>
		<a href="<?php echo esc_url( $this->url( array( 'new' => 1 ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add new template', 'mc-composer' ); ?></a>
		<p class="mcc-hint"><?php esc_html_e( 'The default template is pre-selected when you write a newsletter. You can pick another one per newsletter.', 'mc-composer' ); ?></p>

		<table class="widefat striped mcc-templates">
			<thead><tr><th><?php esc_html_e( 'Name', 'mc-composer' ); ?></th><th><?php esc_html_e( 'Last edited', 'mc-composer' ); ?></th><th><?php esc_html_e( 'Actions', 'mc-composer' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $all as $id => $t ) : ?>
				<tr>
					<td>
						<strong><a href="<?php echo esc_url( $this->url( array( 'edit' => $id ) ) ); ?>"><?php echo esc_html( $t['name'] ); ?></a></strong>
						<?php if ( $id === $default ) : ?><span class="mcc-badge"><?php esc_html_e( 'Default', 'mc-composer' ); ?></span><?php endif; ?>
						<?php if ( $t['builtin'] ) : ?><span class="mcc-hint">&nbsp;<?php esc_html_e( '(read-only, make a copy to change it)', 'mc-composer' ); ?></span><?php endif; ?>
					</td>
					<td><?php echo esc_html( $t['builtin'] ? '—' : mcc_template_edited_label( $t ) ); ?></td>
					<td class="mcc-actions">
						<a href="<?php echo esc_url( $this->url( array( 'edit' => $id ) ) ); ?>"><?php echo $t['builtin'] ? esc_html__( 'View', 'mc-composer' ) : esc_html__( 'Edit', 'mc-composer' ); ?></a>
						| <a href="<?php echo esc_url( $this->url( array( 'copy' => $id ) ) ); ?>"><?php esc_html_e( 'Copy', 'mc-composer' ); ?></a>
						<?php if ( $id !== $default ) : ?>
							| <?php $this->action_link( 'default', $id, __( 'Make default', 'mc-composer' ) ); ?>
						<?php endif; ?>
						<?php if ( ! $t['builtin'] ) : ?>
							| <?php $this->action_link( 'delete', $id, __( 'Delete', 'mc-composer' ), true ); ?>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	private function action_link( $do, $id, $label, $danger = false ) {
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=mcc_template&do=' . $do . '&id=' . rawurlencode( $id ) ), 'mcc_template' );
		$js  = $danger ? ' onclick="return confirm(\'' . esc_js( __( 'Delete this template?', 'mc-composer' ) ) . '\');"' : '';
		printf( '<a href="%s" class="%s"%s>%s</a>', esc_url( $url ), $danger ? 'mcc-danger' : '', $js, esc_html( $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	private function edit_screen( $edit, $copy ) {
		$all  = mcc_get_templates();
		$id   = '';
		$name = '';
		$html = '';
		$ro   = false;

		if ( $edit && isset( $all[ $edit ] ) ) {
			$id   = $edit;
			$name = $all[ $edit ]['name'];
			$html = mcc_get_template( $edit );
			$ro   = $all[ $edit ]['builtin'];
		} elseif ( $copy && isset( $all[ $copy ] ) ) {
			/* translators: %s: template name */
			$name = sprintf( __( '%s (copy)', 'mc-composer' ), $all[ $copy ]['name'] );
			$html = mcc_get_template( $copy );
		}
		?>
		<h1><?php echo $ro ? esc_html__( 'View template', 'mc-composer' ) : ( $id ? esc_html__( 'Edit template', 'mc-composer' ) : esc_html__( 'New template', 'mc-composer' ) ); ?></h1>
		<p><a href="<?php echo esc_url( $this->url() ); ?>">&larr; <?php esc_html_e( 'All templates', 'mc-composer' ); ?></a></p>
		<?php if ( $id && ! $ro ) : ?>
			<p class="mcc-hint"><?php esc_html_e( 'Last edited:', 'mc-composer' ); ?> <?php echo esc_html( mcc_template_edited_label( $all[ $id ] ) ); ?></p>
		<?php endif; ?>

		<?php if ( $ro ) : ?>
			<div class="notice notice-info inline"><p>
				<?php esc_html_e( 'This is the built-in template and cannot be changed here.', 'mc-composer' ); ?>
				<a href="<?php echo esc_url( $this->url( array( 'copy' => $id ) ) ); ?>"><?php esc_html_e( 'Make a copy to edit it.', 'mc-composer' ); ?></a>
			</p></div>
		<?php endif; ?>

		<?php if ( '' !== $html ) : ?>
			<?php if ( false === strpos( $html, '*|UNSUB|*' ) ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'This template has no *|UNSUB|* tag. Mailchimp requires an unsubscribe link and will refuse to send without it.', 'mc-composer' ); ?></p></div>
			<?php endif; ?>
			<?php if ( false === strpos( $html, '{{content}}' ) ) : ?>
				<div class="notice notice-info inline"><p><?php esc_html_e( 'This template has no {{content}} placeholder: it is a complete email with its own text. The items on the Write page are not used, and only a subject is needed to send it.', 'mc-composer' ); ?></p></div>
			<?php endif; ?>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mcc_template">
			<input type="hidden" name="do" value="save">
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>">
			<?php wp_nonce_field( 'mcc_template' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="mcc_tpl_name"><?php esc_html_e( 'Name', 'mc-composer' ); ?></label></th>
					<td><input type="text" id="mcc_tpl_name" name="name" class="regular-text" value="<?php echo esc_attr( $name ); ?>" required <?php echo $ro ? 'readonly' : ''; ?>></td>
				</tr>
				<tr>
					<th scope="row"><label for="mcc_tpl_html"><?php esc_html_e( 'HTML', 'mc-composer' ); ?></label></th>
					<td>
						<textarea id="mcc_tpl_html" name="html" rows="28" class="large-text code" <?php echo $ro ? 'readonly' : ''; ?>><?php echo esc_textarea( $html ); ?></textarea>
						<p class="description">
							<?php esc_html_e( 'Placeholders filled in by the plugin:', 'mc-composer' ); ?>
							<code>{{subject}}</code> <code>{{preheader}}</code> <code>{{content}}</code> <code>{{media:ID}}</code>.
							<?php esc_html_e( '{{media:ID}} is the URL of media library file ID (copied to Mailchimp when sending). Leave out {{content}} for a complete email with fixed text.', 'mc-composer' ); ?>
							<?php esc_html_e( 'Mailchimp tags such as *|UNSUB|*, *|ARCHIVE|* and feed blocks work as usual, and are translated when you send with Laposta. On the free Mailchimp plan, keep *|REWARDS|* in the footer.', 'mc-composer' ); ?>
						</p>
					</td>
				</tr>
				<?php if ( ! $ro ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Default', 'mc-composer' ); ?></th>
					<td><label><input type="checkbox" name="make_default" value="1" <?php checked( $id && mcc_default_template_id() === $id ); ?>> <?php esc_html_e( 'Pre-select this template when writing a newsletter', 'mc-composer' ); ?></label></td>
				</tr>
				<?php endif; ?>
			</table>
			<?php if ( ! $ro ) { submit_button( __( 'Save template', 'mc-composer' ) ); } ?>
		</form>
		<?php
	}

	/* ---------------- actions ---------------- */

	public function handle() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'mc-composer' ) );
		}
		check_admin_referer( 'mcc_template' );

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput
		$do = sanitize_key( $_REQUEST['do'] ?? '' );
		$id = sanitize_key( $_REQUEST['id'] ?? '' );
		// phpcs:enable

		$templates = (array) get_option( 'mcc_templates', array() );
		$all       = mcc_get_templates();

		switch ( $do ) {
			case 'save':
				$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
				$html = (string) wp_unslash( $_POST['html'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				if ( ! current_user_can( 'unfiltered_html' ) ) {
					$html = wp_kses_post( $html );
				}
				if ( '' === $name || '' === trim( $html ) ) {
					$this->back( 'error', __( 'A template needs a name and HTML.', 'mc-composer' ), $id ? array( 'edit' => $id ) : array( 'new' => 1 ) );
				}
				if ( isset( $all[ $id ] ) && $all[ $id ]['builtin'] ) {
					$this->back( 'error', __( 'The built-in template cannot be changed. Make a copy instead.', 'mc-composer' ) );
				}
				if ( ! $id || ! isset( $templates[ $id ] ) ) {
					$id = 't' . strtolower( wp_generate_password( 8, false, false ) );
				}
				$templates[ $id ] = mcc_template_entry( $templates[ $id ] ?? null, $name, $html );
				update_option( 'mcc_templates', $templates, false );
				if ( ! empty( $_POST['make_default'] ) ) {
					update_option( 'mcc_default_template', $id );
				} elseif ( mcc_default_template_id() === $id ) {
					delete_option( 'mcc_default_template' );
				}
				$this->back( 'success', __( 'Template saved.', 'mc-composer' ), array( 'edit' => $id ) );
				break;

			case 'delete':
				if ( isset( $templates[ $id ] ) ) {
					unset( $templates[ $id ] );
					update_option( 'mcc_templates', $templates, false );
					if ( get_option( 'mcc_default_template' ) === $id ) {
						delete_option( 'mcc_default_template' );
					}
				}
				$this->back( 'success', __( 'Template deleted.', 'mc-composer' ) );
				break;

			case 'default':
				if ( isset( $all[ $id ] ) ) {
					update_option( 'mcc_default_template', $id );
				}
				$this->back( 'success', __( 'Default template changed.', 'mc-composer' ) );
				break;
		}
		$this->back( 'error', __( 'Unknown action.', 'mc-composer' ) );
	}

	private function back( $type, $msg, $args = array() ) {
		set_transient( 'mcc_tpl_notice_' . get_current_user_id(), array( 'type' => $type, 'msg' => $msg ), MINUTE_IN_SECONDS * 5 );
		wp_safe_redirect( $this->url( $args ) );
		exit;
	}
}
