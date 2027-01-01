<?php
/**
 * Lets AI assistants (Claude and others) use the newsletter composer.
 *
 * Every action is registered as a WordPress "ability" (Abilities API, WordPress 6.9+).
 * The MCP Adapter plugin turns these abilities into MCP tools, so an AI client that is
 * connected to this site can write the draft, add photos, pick a template, preview it
 * and send test emails. It works as the WordPress user it is connected with: the draft
 * it writes is one of that user's drafts on Velo Nieuwsbrief → Write.
 *
 * Sending to the whole audience is only possible when it is switched on in
 * Velo Nieuwsbrief → Settings, and the assistant must repeat the exact subject to confirm.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCC_Abilities {

	const NS       = 'mc-composer/';
	const CATEGORY = 'newsletter';
	const MAX_UPLOAD_BYTES = 10000000;

	public static function init() {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category( self::CATEGORY, array(
			'label'       => __( 'Newsletter', 'mc-composer' ),
			'description' => __( 'Write, preview and test the club newsletter that is sent through Mailchimp or Laposta.', 'mc-composer' ),
		) );
	}

	/* =========================================================
	 * Registration
	 * ======================================================= */

	private static function meta( $readonly, $destructive, $idempotent ) {
		return array(
			'annotations'  => array(
				'readonly'    => $readonly,
				'destructive' => $destructive,
				'idempotent'  => $idempotent,
			),
			'show_in_rest' => true,
			'public'       => true,                                  // WordPress 7.1+ flag for AI clients.
			'mcp'          => array( 'public' => true, 'type' => 'tool' ), // MCP Adapter.
		);
	}

	private static function item_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'heading' => array(
					'type'        => 'string',
					'description' => 'Title of the item. Required before a test or a real send.',
				),
				'text'    => array(
					'type'        => 'string',
					'description' => 'Body text as simple HTML: <p>, <strong>, <em>, <a href>, <ul>/<ol>/<li>. Plain text with blank lines between paragraphs also works.',
				),
				'image'   => array(
					'type'        => 'integer',
					'description' => 'Optional media library attachment ID of a photo, shown full width under the heading. Use find-media or add-image to get one. 0 = no photo.',
				),
				'buttons' => array(
					'type'        => 'array',
					'description' => 'Optional buttons under the text. A button can link to a web page or to a file in the media library (that file is copied to Mailchimp when sending).',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'label' => array( 'type' => 'string' ),
							'url'   => array( 'type' => 'string' ),
						),
						'required'   => array( 'label', 'url' ),
					),
				),
			),
		);
	}

	private static function draft_id_schema() {
		return array(
			'type'        => 'string',
			'description' => 'Which draft, as listed by get-overview. Leave out for the open draft: the one last worked on in wp-admin.',
		);
	}

	private static function obj() {
		return array( 'type' => 'object' );
	}

	public static function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$perm = array( __CLASS__, 'can_use' );

		wp_register_ability( self::NS . 'get-overview', array(
			'label'               => __( 'Newsletter overview', 'mc-composer' ),
			'description'         => 'Start here. Shows which services (Mailchimp, Laposta) are set up, the audience and its size, the sender, the available templates (id, name, which is the default), whether AI may send to the audience, a summary of the open draft (the one last worked on in wp-admin), the list of all drafts with their draft_id, and the newsletters that are planned.',
			'category'            => self::CATEGORY,
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'get_overview' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( true, false, true ),
		) );

		wp_register_ability( self::NS . 'get-draft', array(
			'label'               => __( 'Get newsletter draft', 'mc-composer' ),
			'description'         => 'Returns one full newsletter draft (the open one, unless you pass draft_id): subject, preview text, template, test email addresses and every item (heading, text, photo, buttons), plus which title fields are still empty.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array( 'draft_id' => self::draft_id_schema() ),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'get_draft' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( true, false, true ),
		) );

		wp_register_ability( self::NS . 'save-draft', array(
			'label'               => __( 'Save newsletter draft', 'mc-composer' ),
			'description'         => 'Changes a newsletter draft: the open one, or the one in draft_id. Set new_draft to true to start a separate draft and leave the others alone. Only the fields you pass change. items_mode "replace" (default) replaces all items, "append" adds the given items at the end. Every item needs a heading before a test or send. Nothing is sent. The draft is then in the draft list on Velo Nieuwsbrief → Write in wp-admin.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array(
					'draft_id'    => self::draft_id_schema(),
					'new_draft'   => array( 'type' => 'boolean', 'default' => false, 'description' => 'True = make a new draft. Do not combine with draft_id.' ),
					'subject'     => array( 'type' => 'string', 'description' => 'Email subject line, also the name of the draft in the list. Required: a draft without a subject is not saved.' ),
					'preheader'   => array( 'type' => 'string', 'description' => 'Preview text shown after the subject in the inbox.' ),
					'template'    => array( 'type' => 'string', 'description' => 'Template id from get-overview.' ),
					'test_emails' => array( 'type' => 'string', 'description' => 'Comma-separated addresses that get test emails.' ),
					'provider'    => array( 'type' => 'string', 'enum' => array( 'mailchimp', 'laposta' ), 'description' => 'Which service sends the test and the newsletter. Required when both are set up; ask the user which one.' ),
					'send_at'     => array( 'type' => 'string', 'description' => 'When to send, as "YYYY-MM-DD HH:MM" in the site\'s time zone; "" = right away. Laposta only. Saving it plans nothing: that happens with send-to-audience, or when a person presses the button.' ),
					'items'       => array( 'type' => 'array', 'items' => self::item_schema() ),
					'items_mode'  => array( 'type' => 'string', 'enum' => array( 'replace', 'append' ), 'default' => 'replace' ),
				),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'save_draft' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( false, false, true ),
		) );

		wp_register_ability( self::NS . 'delete-draft', array(
			'label'               => __( 'Delete newsletter draft', 'mc-composer' ),
			'description'         => 'Deletes one draft without sending it. This cannot be undone. draft_id is required (from get-overview), so the open draft is never deleted by leaving it out. Planned and sent newsletters are not drafts and are not touched. Only call this when the user asked to delete that draft, or to clean up a test draft you made yourself.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array( 'draft_id' => array( 'type' => 'string', 'description' => 'The draft to delete, as listed by get-overview.' ) ),
				'required'   => array( 'draft_id' ),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'delete_draft' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( false, true, true ),
		) );

		wp_register_ability( self::NS . 'find-media', array(
			'label'               => __( 'Find photos and files', 'mc-composer' ),
			'description'         => 'Searches the WordPress media library. Returns attachment IDs (use them as an item\'s image) and URLs (use them as a button link to a file). Newest first.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array(
					'search' => array( 'type' => 'string', 'description' => 'Words in the title, caption or file name. Empty = newest.' ),
					'kind'   => array( 'type' => 'string', 'enum' => array( 'image', 'file', 'any' ), 'default' => 'image' ),
					'limit'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ),
				),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'find_media' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( true, false, true ),
		) );

		wp_register_ability( self::NS . 'add-image', array(
			'label'               => __( 'Add a photo or file', 'mc-composer' ),
			'description'         => 'Adds a photo (JPG, PNG, GIF, WebP) or a document (PDF, Word, Excel) to the media library, from a public URL or from base64 data, and returns its attachment ID and URL. Give either url, or data_base64 together with filename.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array(
					'url'         => array( 'type' => 'string', 'description' => 'Public http(s) URL to download the file from.' ),
					'data_base64' => array( 'type' => 'string', 'description' => 'The file itself, base64-encoded (max 10 MB).' ),
					'filename'    => array( 'type' => 'string', 'description' => 'File name with extension, e.g. "teamfoto.jpg". Required with data_base64.' ),
					'title'       => array( 'type' => 'string' ),
					'alt'         => array( 'type' => 'string', 'description' => 'Alt text for a photo: describe what is in it.' ),
				),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'add_image' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( false, false, false ),
		) );

		wp_register_ability( self::NS . 'preview', array(
			'label'               => __( 'Preview newsletter', 'mc-composer' ),
			'description'         => 'Builds the email HTML of a draft (the open one, or the one in draft_id) in its template, without sending or uploading anything. Feed blocks show the current items; tags like *|UNSUB|* are only filled in when sending. Also lists empty title fields.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array( 'draft_id' => self::draft_id_schema() ),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'preview' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( true, false, true ),
		) );

		wp_register_ability( self::NS . 'send-test', array(
			'label'               => __( 'Send test email', 'mc-composer' ),
			'description'         => 'Sends a draft (the open one, or the one in draft_id) as a test email through the draft\'s provider (Mailchimp or Laposta), to the given addresses or else to the draft\'s test addresses. The subject and every item heading must be filled in, and the provider chosen when both are set up. With Mailchimp, photos and files are copied there. Only the test addresses receive it, not the audience.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array(
					'draft_id' => self::draft_id_schema(),
					'emails'   => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Optional. Overrides and saves the draft\'s test addresses.' ),
				),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'send_test' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( false, false, false ),
		) );

		wp_register_ability( self::NS . 'send-to-audience', array(
			'label'               => __( 'Send newsletter to audience', 'mc-composer' ),
			'description'         => 'Sends a draft (the open one, or the one in draft_id) to EVERYONE in the Mailchimp audience or Laposta list, depending on the draft\'s provider. Cannot be undone. The draft is removed from the list afterwards. A draft with send_at is planned in Laposta for that moment instead of sent right away (planned_for in the answer), and can be cancelled by a person on Velo Nieuwsbrief → Write; tell the user which of the two will happen. Only works when "Allow AI assistants to send" is switched on in Velo Nieuwsbrief → Settings. Only call this when the user explicitly asked to send now, and pass the exact subject as confirm_subject.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'draft_id'        => self::draft_id_schema(),
					'confirm_subject' => array( 'type' => 'string', 'description' => 'Must be exactly the draft subject.' ),
				),
				'required'   => array( 'confirm_subject' ),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'send_to_audience' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( false, true, false ),
		) );

		/* ---------- templates ---------- */

		wp_register_ability( self::NS . 'list-templates', array(
			'label'               => __( 'List newsletter templates', 'mc-composer' ),
			'description'         => 'All templates: id, name, when and by whom it was last edited (empty if unknown or built in; "ai" = through an assistant), whether it is built in (read-only), the default, and whether it is standalone (a complete email with fixed text and no {{content}} placeholder, so the draft items are not used).',
			'category'            => self::CATEGORY,
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'list_templates' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( true, false, true ),
		) );

		wp_register_ability( self::NS . 'get-template', array(
			'label'               => __( 'Get a newsletter template', 'mc-composer' ),
			'description'         => 'Returns the HTML of one template, plus warnings (missing *|UNSUB|* or *|REWARDS|*, images that cannot be found). Read a built-in one to start a new design from it.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array( 'id' => array( 'type' => 'string', 'description' => 'Template id from list-templates.' ) ),
				'required'   => array( 'id' ),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'get_template' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( true, false, true ),
		) );

		wp_register_ability( self::NS . 'save-template', array(
			'label'               => __( 'Save a newsletter template', 'mc-composer' ),
			'description'         => 'Creates a new template (leave id empty) or replaces one of your own templates (id from list-templates). Built-in templates can never be changed. The HTML is a complete email. Placeholders: {{subject}}, {{preheader}}, {{content}} (the draft items; leave it out for a standalone mail with fixed text). Images: upload them first with add-image (from a public URL or base64) and write {{media:ATTACHMENT_ID}} where the URL goes, also inside background-image and VML; they are copied to Mailchimp when sending. Keep each image under 1 MB, or it is shrunk (and a GIF stops moving). Keep *|UNSUB|* and *|REWARDS|* in the footer. Nothing is sent; returns warnings.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'id'           => array( 'type' => 'string', 'description' => 'Empty = new template. Otherwise the id of one of your own templates to replace.' ),
					'name'         => array( 'type' => 'string', 'description' => 'Name shown in the template list.' ),
					'html'         => array( 'type' => 'string', 'description' => 'The complete email HTML.' ),
					'make_default' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Pre-select it on the Write page.' ),
				),
				'required'   => array( 'name', 'html' ),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'save_template' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( false, false, true ),
		) );

		wp_register_ability( self::NS . 'delete-template', array(
			'label'               => __( 'Delete a newsletter template', 'mc-composer' ),
			'description'         => 'Deletes one of your own templates. Built-in templates cannot be deleted. Only call this when the user asked to delete that template.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array( 'id' => array( 'type' => 'string' ) ),
				'required'   => array( 'id' ),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'delete_template' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( false, true, true ),
		) );

		wp_register_ability( self::NS . 'preview-template', array(
			'label'               => __( 'Preview a template', 'mc-composer' ),
			'description'         => 'Builds the email HTML of any template with the current draft (subject, preview text and items), without saving the draft, sending or uploading anything. Images use their WordPress URLs.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array( 'id' => array( 'type' => 'string' ) ),
				'required'   => array( 'id' ),
			),
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'preview_template' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( true, false, true ),
		) );

		wp_register_ability( self::NS . 'list-sent', array(
			'label'               => __( 'List sent newsletters', 'mc-composer' ),
			'description'         => 'The newsletters sent from this site, newest first, with subject, date and online link. Useful to match tone and topics of earlier editions.',
			'category'            => self::CATEGORY,
			'output_schema'       => self::obj(),
			'execute_callback'    => array( __CLASS__, 'list_sent' ),
			'permission_callback' => $perm,
			'meta'                => self::meta( true, false, true ),
		) );
	}

	public static function can_use( $input = null ) {
		return current_user_can( 'manage_options' );
	}

	/* =========================================================
	 * Helpers
	 * ======================================================= */

	private static function in( $input ) {
		return is_array( $input ) ? $input : array();
	}

	private static function templates_out() {
		$out     = array();
		$default = mcc_default_template_id();
		foreach ( mcc_get_templates() as $id => $t ) {
			$out[] = array(
				'id'       => (string) $id,
				'name'     => $t['name'],
				'built_in'   => (bool) $t['builtin'],
				'last_edited'    => $t['edited'] ? wp_date( 'Y-m-d H:i', $t['edited'] ) : '',
				'last_edited_by' => $t['edited_by'],
				'default'    => $id === $default,
				'standalone' => mcc_template_is_standalone( $id ),
			);
		}
		return $out;
	}

	private static function draft_out( array $draft ) {
		$templates = mcc_get_templates();
		$items     = array();
		foreach ( array_values( $draft['items'] ) as $n => $it ) {
			$img_url = $it['image'] ? wp_get_attachment_image_url( (int) $it['image'], 'large' ) : '';
			$items[] = array(
				'number'    => $n + 1,
				'heading'   => $it['heading'],
				'text'      => $it['text'],
				'image'     => (int) $it['image'],
				'image_url' => $img_url ? $img_url : '',
				'buttons'   => array_values( $it['buttons'] ),
			);
		}
		return array(
			'draft_id'               => $draft['draft_id'],
			'subject'                => $draft['subject'],
			'preheader'              => $draft['preheader'],
			'template'               => $draft['template'],
			'template_name'          => $templates[ $draft['template'] ]['name'] ?? '',
			'test_emails'            => $draft['test_emails'],
			'provider'               => MCC_Service::provider( $draft ),
			'send_at'                => trim( $draft['send_date'] . ' ' . $draft['send_time'] ), // '' = right away.
			'send_at_passed'         => MCC_Service::plan_expired( $draft ),
			'items'                  => $items,
			'missing_subject'        => '' === trim( $draft['subject'] ),
			'items_without_heading'  => MCC_Service::items_without_heading( $draft ),
			'template_standalone'    => mcc_template_is_standalone( $draft['template'] ),
			'edit_url'               => admin_url( 'admin.php?page=mcc-compose&draft=' . $draft['draft_id'] ),
		);
	}

	/** The draft an ability works on. @return array|WP_Error */
	private static function pick_draft( array $in ) {
		$id    = sanitize_key( (string) ( $in['draft_id'] ?? '' ) );
		$draft = MCC_Service::get_draft( get_current_user_id(), $id );
		return $draft ? $draft : new WP_Error( 'mcc_draft', sprintf( 'There is no draft "%s": it was sent or deleted, or the id is wrong. get-overview lists the drafts.', $id ) );
	}

	/* =========================================================
	 * Callbacks
	 * ======================================================= */

	public static function get_overview( $input = null ) {
		$uid   = get_current_user_id();
		$all   = MCC_Service::drafts( $uid );
		$draft = MCC_Service::get_draft( $uid );
		$aud   = MCC_Service::audience();
		$ready = MCC_Service::laposta_ready();
		$list  = $ready ? MCC_Service::recipients( 'laposta' ) : null;
		return array(
			'mailchimp_ready'   => (bool) MCC_Service::is_ready(),
			'laposta_ready'     => (bool) $ready,
			'laposta_list'      => $list ? $list['name'] : '',
			'laposta_list_size' => $list ? $list['count'] : null,
			'audience'          => $aud ? $aud['name'] : '',
			'audience_size'     => $aud ? $aud['count'] : null,
			'from_name'         => (string) get_option( 'mcc_from_name', get_bloginfo( 'name' ) ),
			'reply_to'          => (string) get_option( 'mcc_reply_to', '' ),
			'templates'         => self::templates_out(),
			'ai_can_send'       => '1' === get_option( 'mcc_ai_can_send' ),
			'draft'             => array(
				'draft_id'   => isset( $all[ $draft['draft_id'] ] ) ? $draft['draft_id'] : '', // '' = nothing open.
				'subject'    => $draft['subject'],
				'template'   => $draft['template'],
				'provider'   => MCC_Service::provider( $draft ),
				'item_count' => count( $draft['items'] ),
				'headings'   => array_map( function ( $it ) { return $it['heading']; }, array_values( $draft['items'] ) ),
			),
			'drafts'            => array_values( array_map( function ( $d ) {
				return array(
					'draft_id' => $d['draft_id'],
					'subject'  => $d['subject'],
					'saved_at' => wp_date( 'Y-m-d H:i', $d['updated'] ),
				);
			}, $all ) ),
			'planned'           => array_values( array_map( function ( $p ) {
				return array(
					'subject'     => $p['subject'],
					'planned_for' => wp_date( 'Y-m-d H:i', $p['time'] ),
					'status'      => $p['status'],
				);
			}, MCC_Service::planned() ) ),
			'timezone'          => wp_timezone_string(),
			'edit_url'          => admin_url( 'admin.php?page=mcc-compose' ),
		);
	}

	/* ---------- templates ---------- */

	public static function list_templates( $input = null ) {
		return array(
			'templates'  => self::templates_out(),
			'manage_url' => admin_url( 'admin.php?page=mcc-templates' ),
		);
	}

	private static function template_id( $in ) {
		$id = sanitize_key( (string) ( $in['id'] ?? '' ) );
		if ( ! isset( mcc_get_templates()[ $id ] ) ) {
			return new WP_Error( 'mcc_template', sprintf( 'Unknown template "%s". Use an id from list-templates.', $id ) );
		}
		return $id;
	}

	public static function get_template( $input = null ) {
		$id = self::template_id( self::in( $input ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$all  = mcc_get_templates();
		$html = mcc_get_template( $id );
		return array(
			'id'         => $id,
			'name'       => $all[ $id ]['name'],
			'built_in'   => (bool) $all[ $id ]['builtin'],
			'standalone' => mcc_template_is_standalone( $id ),
			'html'       => $html,
			'warnings'   => mcc_template_warnings( $html ),
		);
	}

	public static function save_template( $input = null ) {
		$in  = self::in( $input );
		$res = mcc_save_template( $in['id'] ?? '', $in['name'] ?? '', $in['html'] ?? '', ! empty( $in['make_default'] ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$html     = mcc_get_template( $res['id'] );
		$warnings = mcc_template_warnings( $html );
		if ( $res['filtered'] ) {
			array_unshift( $warnings, 'Your WordPress user may not save unfiltered HTML, so parts of the HTML were removed. Check it with get-template.' );
		}
		return array(
			'id'         => $res['id'],
			'standalone' => mcc_template_is_standalone( $res['id'] ),
			'default'    => mcc_default_template_id() === $res['id'],
			'warnings'   => $warnings,
			'edit_url'   => admin_url( 'admin.php?page=mcc-templates&edit=' . rawurlencode( $res['id'] ) ),
		);
	}

	public static function delete_template( $input = null ) {
		$in  = self::in( $input );
		$res = mcc_delete_template( $in['id'] ?? '' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array( 'deleted' => sanitize_key( (string) $in['id'] ) );
	}

	public static function preview_template( $input = null ) {
		$id = self::template_id( self::in( $input ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$draft             = MCC_Service::get_draft( get_current_user_id() );
		$draft['template'] = $id;
		$html              = MCC_Service::preview_html( $draft );
		if ( is_wp_error( $html ) ) {
			return $html;
		}
		return array(
			'html'     => $html,
			'warnings' => mcc_template_warnings( mcc_get_template( $id ) ),
		);
	}

	public static function get_draft( $input = null ) {
		$draft = self::pick_draft( self::in( $input ) );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}
		$out = self::draft_out( $draft );
		if ( ! $draft['updated'] ) { // Nothing open: this is an empty newsletter that is not saved yet.
			$out['draft_id'] = '';
			$out['edit_url'] = admin_url( 'admin.php?page=mcc-compose&draft=new' );
		}
		return $out;
	}

	public static function save_draft( $input = null ) {
		$in    = self::in( $input );
		$uid   = get_current_user_id();
		if ( ! empty( $in['new_draft'] ) && ! empty( $in['draft_id'] ) ) {
			return new WP_Error( 'mcc_draft', 'Give either new_draft or draft_id, not both.' );
		}
		$draft = empty( $in['new_draft'] ) ? self::pick_draft( $in ) : MCC_Service::new_draft( $uid );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}

		foreach ( array( 'subject', 'preheader', 'test_emails' ) as $f ) {
			if ( isset( $in[ $f ] ) ) {
				$draft[ $f ] = sanitize_text_field( (string) $in[ $f ] );
			}
		}
		if ( isset( $in['template'] ) ) {
			$tid = sanitize_key( (string) $in['template'] );
			if ( ! isset( mcc_get_templates()[ $tid ] ) ) {
				return new WP_Error( 'mcc_template', sprintf( 'Unknown template "%s". Use one of the ids from get-overview.', $tid ) );
			}
			$draft['template'] = $tid;
		}
		if ( isset( $in['provider'] ) ) {
			if ( ! isset( MCC_Service::PROVIDERS[ $in['provider'] ] ) ) {
				return new WP_Error( 'mcc_provider', 'provider must be mailchimp or laposta.' );
			}
			$draft['provider'] = $in['provider'];
		}
		if ( isset( $in['send_at'] ) ) {
			$at = trim( str_replace( 'T', ' ', (string) $in['send_at'] ) );
			list( $draft['send_date'], $draft['send_time'] ) = array_pad( explode( ' ', $at, 2 ), 2, '' );
			$ok = MCC_Service::planned_time( $draft );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		if ( isset( $in['items'] ) ) {
			$items = MCC_Service::sanitize_items( $in['items'], false );
			if ( 'append' === ( $in['items_mode'] ?? 'replace' ) ) {
				$draft['items'] = array_merge( array_values( $draft['items'] ), $items );
			} else {
				$draft['items'] = $items;
			}
		}
		$first = ! $draft['updated'] && empty( $in['new_draft'] );
		$ok    = MCC_Service::save_draft( $uid, $draft );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( $first ) { // Nothing was open, so this becomes the open draft.
			MCC_Service::open_draft( $uid, $draft['draft_id'] );
		}

		$out          = self::draft_out( $draft );
		$out['saved'] = true;
		return $out;
	}

	public static function delete_draft( $input = null ) {
		$in = self::in( $input );
		// An empty id would pick the open draft, so it is refused here.
		if ( '' === sanitize_key( (string) ( $in['draft_id'] ?? '' ) ) ) {
			return new WP_Error( 'mcc_draft', 'draft_id is required. get-overview lists the drafts.' );
		}
		$draft = self::pick_draft( $in );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}
		MCC_Service::delete_draft( get_current_user_id(), $draft['draft_id'] );
		return array(
			'deleted' => $draft['draft_id'],
			'subject' => $draft['subject'],
		);
	}

	public static function find_media( $input = null ) {
		$in    = self::in( $input );
		$kind  = $in['kind'] ?? 'image';
		$limit = max( 1, min( 50, (int) ( $in['limit'] ?? 20 ) ) );
		$args  = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => $limit,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'no_found_rows'  => true,
		);
		if ( ! empty( $in['search'] ) ) {
			$args['s'] = sanitize_text_field( (string) $in['search'] );
		}
		if ( 'image' === $kind ) {
			$args['post_mime_type'] = 'image';
		} elseif ( 'file' === $kind ) {
			$args['post_mime_type'] = array( 'application', 'text' );
		}
		$out = array();
		foreach ( get_posts( $args ) as $p ) {
			$is_img = wp_attachment_is_image( $p->ID );
			$out[]  = array(
				'id'        => $p->ID,
				'title'     => get_the_title( $p ),
				'mime'      => $p->post_mime_type,
				'is_image'  => $is_img,
				'url'       => wp_get_attachment_url( $p->ID ),
				'thumbnail' => $is_img ? (string) wp_get_attachment_image_url( $p->ID, 'medium' ) : '',
				'alt'       => (string) get_post_meta( $p->ID, '_wp_attachment_image_alt', true ),
				'date'      => get_the_date( 'Y-m-d', $p ),
			);
		}
		return array( 'media' => $out );
	}

	public static function add_image( $input = null ) {
		$in = self::in( $input );
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'mcc_upload_perm', 'This user may not upload files.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		if ( ! empty( $in['url'] ) ) {
			$url = esc_url_raw( (string) $in['url'] );
			if ( ! wp_http_validate_url( $url ) ) {
				return new WP_Error( 'mcc_url', 'Give a public http(s) URL.' );
			}
			$tmp = download_url( $url, 60 );
			if ( is_wp_error( $tmp ) ) {
				return $tmp;
			}
			$name = ! empty( $in['filename'] ) ? (string) $in['filename'] : wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		} elseif ( ! empty( $in['data_base64'] ) ) {
			if ( empty( $in['filename'] ) ) {
				return new WP_Error( 'mcc_filename', 'Give a filename with extension together with data_base64.' );
			}
			$data = (string) $in['data_base64'];
			if ( preg_match( '#^data:[^;]+;base64,#', $data ) ) {
				$data = substr( $data, strpos( $data, ',' ) + 1 );
			}
			$bytes = base64_decode( $data, true );
			if ( false === $bytes || '' === $bytes ) {
				return new WP_Error( 'mcc_base64', 'data_base64 is not valid base64.' );
			}
			if ( strlen( $bytes ) > self::MAX_UPLOAD_BYTES ) {
				return new WP_Error( 'mcc_too_big', 'The file is larger than 10 MB.' );
			}
			$tmp = wp_tempnam( 'mcc-upload' );
			file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$name = (string) $in['filename'];
		} else {
			return new WP_Error( 'mcc_no_source', 'Give either url, or data_base64 with filename.' );
		}

		$name  = sanitize_file_name( $name );
		$check = wp_check_filetype_and_ext( $tmp, $name );
		$ok    = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		if ( empty( $check['type'] ) || ! in_array( $check['type'], $ok, true ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'mcc_type', 'Only JPG, PNG, GIF, WebP, PDF, Word and Excel files can be added.' );
		}
		if ( ! empty( $check['proper_filename'] ) ) {
			$name = $check['proper_filename'];
		}

		$file = array( 'name' => $name, 'tmp_name' => $tmp );
		$post = array();
		if ( ! empty( $in['title'] ) ) {
			$post['post_title'] = sanitize_text_field( (string) $in['title'] );
		}
		$id = media_handle_sideload( $file, 0, null, $post );
		if ( is_wp_error( $id ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return $id;
		}
		if ( ! empty( $in['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) $in['alt'] ) );
		}
		return array(
			'id'       => (int) $id,
			'url'      => wp_get_attachment_url( $id ),
			'is_image' => wp_attachment_is_image( $id ),
		);
	}

	public static function preview( $input = null ) {
		$draft = self::pick_draft( self::in( $input ) );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}
		$html  = MCC_Service::preview_html( $draft );
		if ( is_wp_error( $html ) ) {
			return $html;
		}
		$ok = MCC_Service::validate( $draft );
		return array(
			'html'          => $html,
			'ready_to_send' => ! is_wp_error( $ok ),
			'problem'       => is_wp_error( $ok ) ? $ok->get_error_message() : '',
		);
	}

	public static function send_test( $input = null ) {
		$in    = self::in( $input );
		$uid   = get_current_user_id();
		$draft = self::pick_draft( $in );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}
		if ( ! empty( $in['emails'] ) ) {
			$draft['test_emails'] = implode( ', ', MCC_Service::parse_emails( (array) $in['emails'] ) );
			$ok = MCC_Service::save_draft( $uid, $draft );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		$res = MCC_Service::send_test( $uid, $draft, MCC_Service::parse_emails( $draft['test_emails'] ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array(
			'sent_to'  => $res['emails'],
			'provider' => $res['provider'],
			'warnings' => $res['warnings'],
			'message'  => 'Test sent. It can take a minute to arrive.',
		);
	}

	public static function send_to_audience( $input = null ) {
		$in = self::in( $input );
		if ( '1' !== get_option( 'mcc_ai_can_send' ) ) {
			return new WP_Error( 'mcc_ai_send_off', 'Sending to the audience by AI is switched off. A person has to press "Send to audience" on Velo Nieuwsbrief → Write, or switch it on in Velo Nieuwsbrief → Settings.' );
		}
		$uid   = get_current_user_id();
		$draft = self::pick_draft( $in );
		if ( is_wp_error( $draft ) ) {
			return $draft;
		}
		if ( '' === $draft['subject'] || trim( (string) ( $in['confirm_subject'] ?? '' ) ) !== $draft['subject'] ) {
			return new WP_Error( 'mcc_confirm', 'confirm_subject does not match the draft subject, so nothing was sent.' );
		}
		$res = MCC_Service::send( $uid, $draft );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( ! empty( $res['planned'] ) ) {
			return array(
				'sent'        => false,
				'planned_for' => wp_date( 'Y-m-d H:i', $res['time'] ),
				'subject'     => $res['subject'],
				'provider'    => $res['provider'],
			);
		}
		return array(
			'sent'        => true,
			'subject'     => $res['subject'],
			'provider'    => $res['provider'],
			'archive_url' => $res['archive_url'],
		);
	}

	public static function list_sent( $input = null ) {
		$out = array();
		foreach ( array_reverse( (array) get_option( 'mcc_history', array() ) ) as $h ) {
			$out[] = array(
				'subject'     => $h['subject'] ?? '',
				'sent_at'     => isset( $h['time'] ) ? wp_date( 'Y-m-d H:i', $h['time'] ) : '',
				'provider'    => $h['provider'] ?? 'mailchimp',
				'archive_url' => $h['archive_url'] ?? '',
			);
		}
		return array( 'sent' => $out );
	}
}
