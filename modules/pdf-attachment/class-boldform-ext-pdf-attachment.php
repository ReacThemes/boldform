<?php
/**
 * PDF Attachment module.
 *
 * Generates a PDF of each submission, attaches it to whichever notifications the
 * form asks for, and offers it for download from the entry screen — so whoever
 * needs a filed, printable copy can get one.
 *
 * How it rides on Core: each email's attachment list is filtered, through
 * `boldform_admin_email_attachments` and `boldform_user_email_attachments`
 * (Core 1.1.5). Core re-validates whatever comes back and drops anything that does
 * not resolve to a readable file inside the uploads directory — which is why the
 * PDF is written there rather than to the system temp directory. The download
 * needs no new seam: Core's `boldform_entry_detail_sidebar` already exists.
 *
 * Lifecycle: nothing is stored. On the email path the file exists only for the
 * length of one request — written when the first attachment filter runs, reused
 * by the second (both emails carry the same document), read by wp_mail() while
 * sending, deleted on `boldform_after_notifications`. The directory it passes
 * through is created with a deny-all .htaccess and an index.php, and a sweep of
 * stale files runs alongside each generation, because a fatal between writing and
 * sending would otherwise strand submitted data on disk. The download never
 * touches disk at all: it renders straight to the response, so it always reflects
 * the entry as it stands now, including any admin corrections.
 *
 * Storage: per-form settings in Core's `settings_json` via
 * `boldform_form_settings_extra` — `pa_admin`, `pa_user`, `pa_filename` and
 * `pa_password`, plus the pre-split `pa_enabled` read for back-compat. No table,
 * no migration.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Attaches a generated PDF of the submission to the admin notification.
 */
class BoldForm_Ext_PDF_Attachment implements BoldForm_Ext_Module_Interface {

	/**
	 * Feature-toggle key, matching the key this module is registered under.
	 */
	const MODULE_KEY = 'pdf_attachment';

	/**
	 * Per-form settings keys, stored in Core's settings_json.
	 *
	 * KEY_ENABLED is the original single switch, kept because forms saved before
	 * the per-notification split still carry it. It is read as "the admin
	 * notification is on" and never written again — see settings().
	 */
	const KEY_ENABLED  = 'pa_enabled';
	const KEY_FILENAME = 'pa_filename';

	/**
	 * Per-notification enable keys, one per email block.
	 */
	const KEY_ADMIN = 'pa_admin';
	const KEY_USER  = 'pa_user';

	/**
	 * The email blocks a PDF can be attached to.
	 */
	const BLOCKS = array( 'admin', 'user' );

	/**
	 * Per-form password that opens the generated PDF. Empty means unprotected.
	 */
	const KEY_PASSWORD = 'pa_password';

	/**
	 * admin-post action for downloading an entry's PDF.
	 */
	const DOWNLOAD_ACTION = 'boldform_ext_pdf_download';

	/**
	 * Capability required to download a submission's PDF.
	 *
	 * Matches the capability Core guards the entry screen itself with — the PDF
	 * shows exactly what that screen shows, so a stricter check would be theatre
	 * and a looser one a leak.
	 */
	const DOWNLOAD_CAPABILITY = 'manage_options';

	/**
	 * The Core capability this module cannot work without.
	 */
	const REQUIRES_CAPABILITY = 'admin_email_attachments';

	/**
	 * Directory under wp-upload-dir() that generated PDFs are written to.
	 */
	const TMP_DIR = 'boldform-tmp';

	/**
	 * How long a stray PDF may sit on disk before the sweep removes it.
	 *
	 * Generous enough that a slow SMTP handoff in the same request is never at
	 * risk, short enough that submitted data does not linger.
	 */
	const STALE_SECONDS = 3600;

	/**
	 * Filename used when the template renders to nothing usable.
	 */
	const DEFAULT_FILENAME = 'submission-{entry_id}';

	/**
	 * Longest filename we will produce, before the .pdf suffix.
	 *
	 * Comfortably inside every filesystem's limit once the directory path and
	 * the uniqueness suffix are added.
	 */
	const MAX_FILENAME = 120;

	/**
	 * Longest password we will store.
	 *
	 * 32 because that is all the PDF format uses: the encryption dictionary pads
	 * or truncates both passwords to exactly 32 bytes before deriving the key.
	 * At 64 an admin could set a long password, share all of it, and find the
	 * tail was never part of the key.
	 *
	 * Exact for ASCII, which is what a password meant to be read aloud or pasted
	 * into an email will be. A multibyte password is still cut further by the
	 * format, since this counts characters and the format counts bytes.
	 */
	const MAX_PASSWORD = 32;

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * PDFs written during this request, keyed by entry ID, awaiting cleanup.
	 *
	 * Doubles as the per-request cache that stops the admin and user
	 * notifications each rendering their own copy of the same submission.
	 *
	 * @var array<int, string>
	 */
	private $generated = array();

	/**
	 * This request's private directory under TMP_DIR, with trailing slash.
	 *
	 * Resolved once and reused, so both notifications write into the same place
	 * and cleanup has a single directory to remove.
	 *
	 * @var string
	 */
	private $request_dir = '';

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended plugin instance.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether this feature module is enabled.
	 *
	 * Gated on the Core version as well as the admin's own toggle. Most Extended
	 * modules can let their hooks quietly never fire on an older Core, but this
	 * one would fail visibly and confusingly: the builder would offer a PDF
	 * setting, the admin would switch it on, and the notification would arrive
	 * with nothing attached and no explanation. Reporting the feature as
	 * unavailable keeps the UI honest — it never appears, so it never promises.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( self::MODULE_KEY )
			&& $this->core_supports_attachments();
	}

	/**
	 * Whether Core provides the attachment seam.
	 *
	 * Asks Core what it supports rather than comparing BOLDFORM_VERSION,
	 * which marks the last *released* version. Between releases that constant
	 * names a build lacking a seam it actually has, so a version test hid this
	 * feature throughout development and would have kept hiding it until release
	 * day — a setting the admin had switched on, silently absent.
	 *
	 * @return bool
	 */
	private function core_supports_attachments() {
		return method_exists( 'BoldForm', 'supports' )
			&& BoldForm::supports( self::REQUIRES_CAPABILITY );
	}

	/**
	 * Whether Core can attach anything to the user confirmation.
	 *
	 * Checked separately from the admin capability because the two seams shipped
	 * apart. On a Core that has only the admin one the module still runs — it
	 * just cannot offer the user checkbox, rather than disabling itself wholesale
	 * and taking the working half down with it.
	 *
	 * @return bool
	 */
	private function core_supports_user_attachments() {
		return method_exists( 'BoldForm', 'supports' )
			&& BoldForm::supports( 'user_email_attachments' );
	}

	/**
	 * Registers hooks that must run even while the module is switched off.
	 *
	 * Persistence only. A form's PDF settings have to survive an admin toggling
	 * the feature off and on again — dropping them on save would silently discard
	 * configuration the admin never asked to lose.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_persistent_hooks( BoldForm_Ext_Loader $loader ) {
		$loader->add_filter( 'boldform_form_settings_extra', $this, 'persist_settings', 10, 2 );
	}

	/**
	 * Registers the module's hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		if ( ! $this->is_enabled() ) {
			return;
		}

		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_builder_assets', 20 );
		$loader->add_filter( 'boldform_admin_email_attachments', $this, 'attach_admin_pdf', 10, 4 );

		// The user filter passes $user_email before $entry_id, so it takes five
		// arguments where the admin one takes four.
		if ( $this->core_supports_user_attachments() ) {
			$loader->add_filter( 'boldform_user_email_attachments', $this, 'attach_user_pdf', 10, 5 );
		}

		$loader->add_action( 'boldform_after_notifications', $this, 'cleanup', 10, 3 );

		// Download a submission's PDF from its entry screen. Rendered on demand
		// rather than kept on disk, so nothing accumulates and the file cannot be
		// found by guessing a URL.
		$loader->add_action( 'boldform_entry_detail_sidebar', $this, 'render_download_card' );
		$loader->add_action( 'boldform_entry_detail_enqueue_assets', $this, 'enqueue_entry_assets' );
		$loader->add_action( 'admin_post_' . self::DOWNLOAD_ACTION, $this, 'handle_download' );
	}

	/**
	 * The shared merge-tag engine.
	 *
	 * @return BoldForm_Ext_Merge_Tags
	 */
	private function tags() {
		return $this->ext->get_merge_tags();
	}

	/* --------------------------------------------------------------------- */
	/* Settings persistence                                                   */
	/* --------------------------------------------------------------------- */

	/**
	 * Stores this module's settings alongside the form's own.
	 *
	 * @param array<string, mixed> $extra Extra settings collected so far.
	 * @param array<string, mixed> $data  Raw settings payload from the builder.
	 * @return array<string, mixed>
	 */
	public function persist_settings( $extra, $data ) {
		foreach ( array( self::KEY_ADMIN, self::KEY_USER ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$extra[ $key ] = ! empty( $data[ $key ] );
			}
		}

		if ( array_key_exists( self::KEY_PASSWORD, $data ) ) {
			// Not sanitize_text_field()'d into oblivion: a password may legitimately
			// contain characters that would strip. Control characters go, because
			// they cannot be typed into a PDF reader's prompt anyway.
			$extra[ self::KEY_PASSWORD ] = $this->truncate(
				preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $data[ self::KEY_PASSWORD ] ),
				self::MAX_PASSWORD
			);
		}

		// The pre-split key is carried through untouched when the builder still
		// sends it, so a save from an older cached script cannot silently turn a
		// form's PDF off. settings() reads it as a fallback; nothing writes it.
		if ( array_key_exists( self::KEY_ENABLED, $data ) ) {
			$extra[ self::KEY_ENABLED ] = ! empty( $data[ self::KEY_ENABLED ] );
		}

		if ( array_key_exists( self::KEY_FILENAME, $data ) ) {
			// Kept as free text rather than run through sanitize_file_name() here:
			// at save time this is a template, not a filename, and sanitizing would
			// mangle the merge tags. It becomes a filename in build_filename(),
			// which is where the file-safety rules belong.
			$extra[ self::KEY_FILENAME ] = $this->truncate(
				sanitize_text_field( (string) $data[ self::KEY_FILENAME ] ),
				self::MAX_FILENAME
			);
		}

		return $extra;
	}

	/**
	 * Reads this module's settings off a form record.
	 *
	 * Back-compat: a form saved before the per-notification split has only
	 * `pa_enabled`, which meant "attach to the admin notification". It is read as
	 * the admin value when `pa_admin` is absent, so those forms keep behaving
	 * exactly as they did without a migration. Once the form is saved again the
	 * explicit key is written and the fallback stops mattering.
	 *
	 * @param object $form_record Form row.
	 * @return array{admin: bool, user: bool, filename: string, password: string}
	 */
	private function settings( $form_record ) {
		$settings = $this->tags()->decode_settings( $form_record );

		$admin = array_key_exists( self::KEY_ADMIN, $settings )
			? ! empty( $settings[ self::KEY_ADMIN ] )
			: ! empty( $settings[ self::KEY_ENABLED ] );

		return array(
			'admin'    => $admin,
			'user'     => ! empty( $settings[ self::KEY_USER ] ),
			'filename' => isset( $settings[ self::KEY_FILENAME ] )
				? (string) $settings[ self::KEY_FILENAME ]
				: '',
			'password' => isset( $settings[ self::KEY_PASSWORD ] )
				? (string) $settings[ self::KEY_PASSWORD ]
				: '',
		);
	}

	/* --------------------------------------------------------------------- */
	/* Builder UI                                                             */
	/* --------------------------------------------------------------------- */

	/**
	 * Loads the builder controls that fill Core's attachment slot.
	 *
	 * Keyed off Core's own builder script rather than the screen hook, matching
	 * the other builder-facing modules: if Core did not enqueue the builder,
	 * there is no slot to fill.
	 *
	 * @return void
	 */
	public function enqueue_builder_assets() {
		if ( ! wp_script_is( 'boldform-builder', 'enqueued' ) ) {
			return;
		}

		wp_enqueue_style(
			'boldform-ext-pdf-attachment',
			BOLDFORM_EXT_URL . 'modules/pdf-attachment/assets/pdf-attachment-builder.css',
			array(),
			BOLDFORM_EXT_VERSION
		);

		wp_enqueue_script(
			'boldform-ext-pdf-attachment',
			BOLDFORM_EXT_URL . 'modules/pdf-attachment/assets/pdf-attachment-builder.js',
			array( 'jquery' ),
			BOLDFORM_EXT_VERSION,
			true
		);

		wp_localize_script(
			'boldform-ext-pdf-attachment',
			'boldformExtPdfAttachment',
			array(
				'keys'   => array(
					'admin'    => self::KEY_ADMIN,
					'user'     => self::KEY_USER,
					'legacy'   => self::KEY_ENABLED,
					'filename' => self::KEY_FILENAME,
					'password' => self::KEY_PASSWORD,
				),
				'userSupported' => $this->core_supports_user_attachments(),
				// Shared so the input's maxlength and the stored limit cannot
				// drift apart, since only one of them is obvious to a reader.
				'maxPassword'   => self::MAX_PASSWORD,
				'labels' => array(
					'heading'      => __( 'Attach a PDF of the submission', 'boldform' ),
					'description'  => __( 'Generates a PDF of this submission and attaches it to this email.', 'boldform' ),
					'userWarning'  => __( 'This sends the submission to the address the visitor typed. Double-check before using it on forms that collect sensitive answers.', 'boldform' ),
					'filename'     => __( 'File name', 'boldform' ),
					'filenameHelp' => sprintf(
						/* translators: %s: an example filename template using merge tags. */
						__( 'Merge tags work here — for example %s. The .pdf extension is added for you.', 'boldform' ),
						'quote-{entry_id}'
					),
					'placeholder'  => self::DEFAULT_FILENAME,
					'password'     => __( 'Password (optional)', 'boldform' ),
					'passwordHelp' => __( 'Locks the PDF so it cannot be opened without this password. Leave blank for an unprotected file. The same password applies to every PDF from this form, so share it with whoever needs to read them.', 'boldform' ),
				),
			)
		);
	}

	/* --------------------------------------------------------------------- */
	/* Generation                                                             */
	/* --------------------------------------------------------------------- */

	/**
	 * Adds the generated PDF to the admin notification's attachments.
	 *
	 * Returns the list untouched on every failure path. A PDF that cannot be
	 * produced must not cost the admin their notification — the email carries the
	 * submission in its body regardless, so sending it without the attachment is
	 * strictly better than not sending it.
	 *
	 * @param array<int, string>   $attachments Attachment paths so far.
	 * @param object               $form_record Form record.
	 * @param array<string, mixed> $entry_data  Saved entry data.
	 * @param int                  $entry_id    Saved entry ID (0 if unknown).
	 * @return array<int, string>
	 */
	public function attach_admin_pdf( $attachments, $form_record, $entry_data, $entry_id = 0 ) {
		return $this->maybe_attach( 'admin', $attachments, $form_record, $entry_data, $entry_id );
	}

	/**
	 * Adds the generated PDF to the user confirmation's attachments.
	 *
	 * Signature matches `boldform_user_email_attachments`, which passes the
	 * recipient before the entry ID.
	 *
	 * @param array<int, string>   $attachments Attachment paths so far.
	 * @param object               $form_record Form record.
	 * @param array<string, mixed> $entry_data  Saved entry data.
	 * @param string               $user_email  Detected recipient.
	 * @param int                  $entry_id    Saved entry ID (0 if unknown).
	 * @return array<int, string>
	 */
	public function attach_user_pdf( $attachments, $form_record, $entry_data, $user_email = '', $entry_id = 0 ) {
		return $this->maybe_attach( 'user', $attachments, $form_record, $entry_data, $entry_id );
	}

	/**
	 * Attaches the submission PDF to one email block, if that block wants it.
	 *
	 * The file is generated once per request and reused. Both notifications
	 * describe the same submission, so rendering a second identical PDF for the
	 * user confirmation would double the cost of the slowest thing this module
	 * does — and produce a file with a different name for the same entry.
	 *
	 * @param string               $block       'admin' or 'user'.
	 * @param mixed                $attachments Attachment paths so far.
	 * @param object               $form_record Form record.
	 * @param array<string, mixed> $entry_data  Saved entry data.
	 * @param int                  $entry_id    Saved entry ID (0 if unknown).
	 * @return array<int, string>
	 */
	private function maybe_attach( $block, $attachments, $form_record, $entry_data, $entry_id ) {
		$attachments = (array) $attachments;
		$settings    = $this->settings( $form_record );

		if ( empty( $settings[ $block ] ) ) {
			return $attachments;
		}

		$path = $this->pdf_for_request( $form_record, (array) $entry_data, (int) $entry_id, $settings['filename'] );

		if ( '' === $path ) {
			return $attachments;
		}

		$attachments[] = $path;

		return $attachments;
	}

	/**
	 * Returns this request's PDF, generating it on first use.
	 *
	 * Keyed by entry ID so a request that somehow sends notifications for more
	 * than one entry cannot hand the second entry's email the first entry's PDF.
	 *
	 * @param object               $form_record Form record.
	 * @param array<string, mixed> $entry_data  Saved entry data.
	 * @param int                  $entry_id    Saved entry ID.
	 * @param string               $filename    Filename template.
	 * @return string Absolute path, or '' when nothing could be written.
	 */
	private function pdf_for_request( $form_record, array $entry_data, $entry_id, $filename ) {
		$key = (int) $entry_id;

		if ( isset( $this->generated[ $key ] ) ) {
			return $this->generated[ $key ];
		}

		if ( ! $this->load_library() ) {
			return '';
		}

		$path = $this->write_pdf( $form_record, $entry_data, $entry_id, $filename );

		if ( '' === $path ) {
			return '';
		}

		$this->generated[ $key ] = $path;

		return $path;
	}

	/**
	 * Loads dompdf.
	 *
	 * Deliberately checks for dompdf alone. The entry-export module's loader
	 * requires OpenSpout as well, because it may be asked for a spreadsheet; this
	 * module never is, and failing a PDF because a spreadsheet library is missing
	 * would be a puzzle nobody could solve from the symptom.
	 *
	 * @return bool
	 */
	private function load_library() {
		if ( class_exists( '\Dompdf\Dompdf' ) ) {
			return true;
		}

		$autoload = BOLDFORM_EXT_PATH . 'vendor/autoload.php';

		if ( is_readable( $autoload ) ) {
			require_once $autoload;
		}

		return class_exists( '\Dompdf\Dompdf' );
	}

	/**
	 * Renders the submission and writes it to a file.
	 *
	 * @param object               $form_record Form record.
	 * @param array<string, mixed> $entry_data  Saved entry data.
	 * @param int                  $entry_id    Saved entry ID.
	 * @param string               $template    Filename template.
	 * @return string Absolute path, or '' when nothing could be written.
	 */
	private function write_pdf( $form_record, array $entry_data, $entry_id, $template ) {
		$dir = $this->prepare_directory();

		if ( '' === $dir ) {
			return '';
		}

		$settings = $this->settings( $form_record );
		$binary   = $this->render_pdf( $form_record, $entry_data, $entry_id, $settings['password'] );

		if ( '' === $binary ) {
			return '';
		}

		return $this->write_file(
			$dir,
			$this->build_filename( $form_record, $entry_data, $entry_id, $template ),
			$binary
		);
	}

	/**
	 * Writes the bytes to a file that did not exist a moment ago.
	 *
	 * Creating with 'x' is what makes this safe rather than checking first and
	 * writing after: file_exists() followed by a write is two steps, and another
	 * request can create the file in between, leaving both convinced they own it
	 * and one of them mailing the other's document. 'x' fails if the file exists,
	 * so the loser is told and takes a different name instead of sharing one.
	 *
	 * @param string $dir    Directory with trailing slash.
	 * @param string $name   File name without extension.
	 * @param string $binary PDF bytes.
	 * @return string Absolute path, or '' when nothing could be written.
	 */
	private function write_file( $dir, $name, $binary ) {
		$path = $dir . $name . '.pdf';

		// Write via WP_Filesystem-free primitives on purpose: this runs on the
		// public submission path, where WP_Filesystem may prompt for credentials.
		$handle = @fopen( $path, 'xb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $handle ) {
			$path   = $dir . wp_unique_filename( $dir, $name . '.pdf' );
			$handle = @fopen( $path, 'xb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( false === $handle ) {
			return '';
		}

		$written = fwrite( $handle, $binary ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( false === $written || strlen( $binary ) !== $written ) {
			// A partial file would be mailed as a corrupt attachment. Better to
			// send the notification without it.
			wp_delete_file( $path );

			return '';
		}

		return $path;
	}

	/**
	 * Renders a submission to PDF bytes.
	 *
	 * The single place dompdf is driven, shared by the email path and the
	 * download so the two can never drift into producing different documents.
	 *
	 * @param object               $form_record Form record.
	 * @param array<string, mixed> $entry_data  Saved entry data.
	 * @param int                  $entry_id    Saved entry ID.
	 * @param string               $password    Password to lock the file with, or ''.
	 * @param int|null             $received    When the submission arrived, or null for now.
	 * @return string PDF bytes, or '' on any failure.
	 */
	private function render_pdf( $form_record, array $entry_data, $entry_id, $password = '', $received = null ) {
		try {
			$options = new \Dompdf\Options();
			// No remote fetching. The document is built from submitted data, so an
			// <img src="http://…"> smuggled into a field value would otherwise turn
			// every submission into an outbound request from the server.
			$options->set( 'isRemoteEnabled', false );
			$options->set( 'isHtml5ParserEnabled', true );
			$options->set( 'defaultFont', 'DejaVu Sans' );

			$dompdf = new \Dompdf\Dompdf( $options );
			$dompdf->loadHtml( $this->render_document( $form_record, $entry_data, $entry_id, $received ), 'UTF-8' );
			$dompdf->setPaper( 'A4', 'portrait' );
			$dompdf->render();

			if ( '' !== $password ) {
				// Encryption is applied to the canvas after rendering and before
				// output. Owner password is set to the same value: leaving it empty
				// gives anyone full rights over the file, which would make the
				// protection decorative.
				$canvas = $dompdf->getCanvas();

				if ( $canvas && method_exists( $canvas, 'get_cpdf' ) ) {
					$canvas->get_cpdf()->setEncryption( $password, $password, array( 'print' ) );
				}
			}

			// output(), not stream(). stream() sends headers and echoes the binary,
			// which mid-request would corrupt the response and abort the submission.
			$binary = $dompdf->output();
		} catch ( \Exception $e ) {
			return '';
		} catch ( \Error $e ) {
			// dompdf reaches into the font subsystem and can raise Errors, not just
			// Exceptions, on a malformed document. Neither may escape: this runs on
			// the submission path, where an uncaught throwable loses the entry.
			return '';
		}

		return is_string( $binary ) ? $binary : '';
	}

	/**
	 * Returns the base temp directory, creating and guarding it if needed.
	 *
	 * @return string Absolute path with a trailing slash, or '' on failure.
	 */
	private function base_directory() {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}

		$dir = trailingslashit( $uploads['basedir'] ) . self::TMP_DIR . '/';

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		// Worth having, but not worth trusting -- see prepare_directory(). Deny
		// from all covers Apache; index.php only stops a directory listing.
		$this->protect( $dir . '.htaccess', "Deny from all\n" );
		$this->protect( $dir . 'index.php', "<?php\n// Silence is golden.\n" );

		return $dir;
	}

	/**
	 * Ensures this request has a private directory to write into.
	 *
	 * The per-request random segment is what actually keeps a submission
	 * unreadable, and it does two jobs.
	 *
	 * It closes a guessable URL. The guard files above are not enough: .htaccess
	 * does nothing on nginx, and index.php only prevents a directory listing,
	 * never a direct request for a known name. Filenames here are highly
	 * guessable by design -- the default template is submission-{entry_id} -- so
	 * on nginx anyone who can guess a recent entry ID could fetch that entry's
	 * PDF during the seconds it exists. A random path segment removes the guess.
	 *
	 * It also removes a collision. A filename template with no {entry_id} in it
	 * renders to the same name for every submission, so two visitors submitting
	 * at once would otherwise race for one path -- and the loser could mail the
	 * winner's answers to their own address. Two requests never share a
	 * directory, so that race cannot start.
	 *
	 * @return string Absolute path with a trailing slash, or '' on failure.
	 */
	private function prepare_directory() {
		if ( '' !== $this->request_dir ) {
			return $this->request_dir;
		}

		$base = $this->base_directory();

		if ( '' === $base ) {
			return '';
		}

		$this->sweep( $base );

		// wp_generate_password() with special characters off yields [A-Za-z0-9],
		// which is safe in a path on every filesystem we run on.
		$dir = $base . wp_generate_password( 20, false ) . '/';

		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		$this->request_dir = $dir;

		return $dir;
	}

	/**
	 * Writes a guard file once, without clobbering an existing one.
	 *
	 * @param string $path     Absolute path.
	 * @param string $contents File contents.
	 * @return void
	 */
	private function protect( $path, $contents ) {
		if ( file_exists( $path ) ) {
			return;
		}

		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Deletes PDFs an earlier request failed to clean up.
	 *
	 * Cleanup normally happens on `boldform_after_notifications`, but a fatal
	 * error between writing and sending would skip it and strand a file holding
	 * submitted data. Sweeping here — rather than on cron — keeps the guarantee
	 * self-contained: if nothing generates PDFs any more, there is nothing left
	 * to clean, and if something does, the sweep runs.
	 *
	 * Sweeps both shapes: the per-request subdirectories written now, and loose
	 * PDFs sitting directly in the base from before per-request directories
	 * existed. A site upgrading mid-flight can have both.
	 *
	 * @param string $dir Base directory to sweep, with trailing slash.
	 * @return void
	 */
	private function sweep( $dir ) {
		$cutoff = time() - self::STALE_SECONDS;

		foreach ( (array) glob( $dir . '*.pdf' ) as $file ) {
			$modified = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( false !== $modified && $modified < $cutoff ) {
				wp_delete_file( $file );
			}
		}

		foreach ( (array) glob( $dir . '*', GLOB_ONLYDIR ) as $stale ) {
			$modified = @filemtime( $stale ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( false === $modified || $modified >= $cutoff ) {
				continue;
			}

			$this->remove_directory( trailingslashit( $stale ) );
		}
	}

	/**
	 * Deletes a request directory and the PDFs in it.
	 *
	 * Only ever removes *.pdf and then the directory itself, so a path that
	 * somehow pointed somewhere unexpected cannot take anything else with it.
	 *
	 * @param string $dir Directory with trailing slash.
	 * @return void
	 */
	private function remove_directory( $dir ) {
		foreach ( (array) glob( $dir . '*.pdf' ) as $file ) {
			wp_delete_file( $file );
		}

		@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Turns the filename template into a safe, unique file name.
	 *
	 * @param object               $form_record Form record.
	 * @param array<string, mixed> $entry_data  Saved entry data.
	 * @param int                  $entry_id    Saved entry ID.
	 * @param string               $template    Filename template.
	 * @return string File name without extension.
	 */
	private function build_filename( $form_record, array $entry_data, $entry_id, $template ) {
		$template = '' !== trim( (string) $template ) ? $template : self::DEFAULT_FILENAME;

		$rendered = $this->tags()->render(
			$template,
			array(
				'form_record' => $form_record,
				'entry_data'  => $entry_data,
				'entry_id'    => (int) $entry_id,
				// Plain text: an HTML-escaped value would put &amp; in a filename.
				'html'        => false,
				'source'      => 'pdf',
			)
		);

		$name = sanitize_file_name( $this->truncate( $rendered, self::MAX_FILENAME ) );

		// A template of nothing but tags that all resolve empty sanitizes to ''.
		// Falling back keeps every attachment named something a person can read.
		if ( '' === $name ) {
			$name = 'submission-' . (int) $entry_id;
		}

		return $name;
	}

	/* --------------------------------------------------------------------- */
	/* Document                                                               */
	/* --------------------------------------------------------------------- */

	/**
	 * Builds the PDF's HTML.
	 *
	 * Mirrors the notification email's field table so the attachment and the
	 * email body tell the same story in the same order.
	 *
	 * @param object               $form_record Form record.
	 * @param array<string, mixed> $entry_data  Saved entry data.
	 * @param int                  $entry_id    Saved entry ID.
	 * @param int|null             $received    When the submission arrived, or null for now.
	 * @return string
	 */
	private function render_document( $form_record, array $entry_data, $entry_id, $received = null ) {
		$title = isset( $form_record->title ) ? (string) $form_record->title : '';
		$title = '' !== trim( $title ) ? $title : __( 'Form submission', 'boldform' );

		$meta = array(
			sprintf(
				/* translators: %s: date and time the submission was received. */
				__( 'Received: %s', 'boldform' ),
				// Formatted the same way Core formats it on the entry screen, so a
				// downloaded copy and the row it came from never disagree. Null
				// means now, which is only correct on the email path -- a download
				// months later must say when the entry arrived, not when it was
				// printed, or the "filed copy" is filed under the wrong date.
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $received )
			),
		);

		if ( $entry_id > 0 ) {
			$meta[] = sprintf(
				/* translators: %d: entry ID. */
				__( 'Entry ID: %d', 'boldform' ),
				(int) $entry_id
			);
		}

		$rows = '';

		foreach ( $entry_data as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$label = ! empty( $field['label'] ) ? (string) $field['label'] : __( 'Field', 'boldform' );
			$type  = ! empty( $field['type'] ) ? (string) $field['type'] : '';
			$value = isset( $field['value'] ) ? $field['value'] : '';

			// Reuse Core's formatter so an array-valued field (multi-select, name,
			// address) reads the same here as it does in the email and the entry
			// screen, rather than this module inventing a third rendering.
			$value = class_exists( 'BoldForm' )
				? BoldForm::format_field_value( $value, $type )
				: ( is_scalar( $value ) ? (string) $value : '' );

			$rows .= '<tr><th>' . esc_html( $label ) . '</th><td>'
				// nl2br AFTER escaping: escaping second would eat the <br>.
				. nl2br( esc_html( (string) $value ) )
				. '</td></tr>';
		}

		if ( '' === $rows ) {
			$rows = '<tr><td class="bf-empty">' . esc_html__( 'This submission had no field values.', 'boldform' ) . '</td></tr>';
		}

		return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>' . $this->css() . '</style></head><body>'
			. '<h1>' . esc_html( $title ) . '</h1>'
			. '<p class="bf-meta">' . esc_html( implode( ' · ', $meta ) ) . '</p>'
			. '<table>' . $rows . '</table>'
			. '</body></html>';
	}

	/**
	 * Document styles.
	 *
	 * DejaVu Sans because it is the widest-covering font dompdf bundles: Latin,
	 * Latin Extended, Cyrillic, Greek, Arabic and common symbols all render.
	 *
	 * Known gap — it carries no CJK glyphs, so Chinese, Japanese and Korean text
	 * comes out blank (verified: getTextWidth() returns 0 for those codepoints).
	 * Fixing it means shipping a CJK font, which is 10-20MB and would more than
	 * double the plugin's size for every user to serve a few. Left as-is
	 * deliberately; the route out, if it is ever asked for, is a filter letting a
	 * site register its own font rather than bundling one for everybody.
	 *
	 * @return string
	 */
	private function css() {
		return 'body{font-family:"DejaVu Sans",sans-serif;font-size:11px;color:#1f2328;margin:0}'
			. 'h1{font-size:18px;margin:0 0 4px}'
			. '.bf-meta{font-size:10px;color:#656d76;margin:0 0 16px}'
			. 'table{width:100%;border-collapse:collapse}'
			. 'th,td{border:1px solid #d0d7de;padding:6px 8px;text-align:left;vertical-align:top}'
			. 'th{width:32%;background:#f6f8fa;font-weight:bold}'
			. 'tr:nth-child(even) td{background:#fbfcfd}'
			. '.bf-empty{color:#656d76;font-style:italic}';
	}

	/* --------------------------------------------------------------------- */
	/* Download from the entry screen                                         */
	/* --------------------------------------------------------------------- */

	/**
	 * Loads the entry-screen card's styles.
	 *
	 * @return void
	 */
	public function enqueue_entry_assets() {
		wp_enqueue_style(
			'boldform-ext-pdf-attachment-entry',
			BOLDFORM_EXT_URL . 'modules/pdf-attachment/assets/pdf-attachment-entry.css',
			array(),
			BOLDFORM_EXT_VERSION
		);
	}

	/**
	 * Renders the Download PDF card in Core's entry-detail sidebar.
	 *
	 * Shown for every entry the viewer may read, regardless of whether the form
	 * attaches a PDF to its emails. Those are different questions: "should this
	 * be mailed automatically" and "may I have a copy of this submission now".
	 *
	 * @param object $entry Entry row.
	 * @return void
	 */
	public function render_download_card( $entry ) {
		$entry_id = isset( $entry->id ) ? (int) $entry->id : 0;

		if ( $entry_id <= 0 || ! current_user_can( self::DOWNLOAD_CAPABILITY ) ) {
			return;
		}

		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => self::DOWNLOAD_ACTION,
					'entry_id' => $entry_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::DOWNLOAD_ACTION . '_' . $entry_id
		);
		?>
		<div class="boldform-ext-pdf-card">
			<h2 class="boldform-ext-pdf-card__title">
				<span class="dashicons dashicons-media-document"></span>
				<?php esc_html_e( 'PDF', 'boldform' ); ?>
			</h2>
			<p class="boldform-ext-pdf-card__description">
				<?php esc_html_e( 'A printable copy of this submission, built when you ask for it.', 'boldform' ); ?>
			</p>
			<a class="button button-secondary boldform-ext-pdf-card__button" href="<?php echo esc_url( $url ); ?>">
				<span class="dashicons dashicons-download"></span>
				<?php esc_html_e( 'Download PDF', 'boldform' ); ?>
			</a>
		</div>
		<?php
	}

	/**
	 * Streams an entry's PDF to the browser.
	 *
	 * Regenerates from the stored entry rather than serving a file. Nothing is
	 * left on disk to be found by guessing a URL, the download always reflects
	 * the entry as it stands now (an admin may have corrected it since), and the
	 * privacy property of the email path — no submitted data at rest outside the
	 * database — holds here too.
	 *
	 * @return void
	 */
	public function handle_download() {
		$entry_id = isset( $_GET['entry_id'] ) ? absint( wp_unslash( $_GET['entry_id'] ) ) : 0;

		// Capability first: a valid nonce proves the request came from a BoldForm
		// screen, not that this user may read this entry.
		if ( ! current_user_can( self::DOWNLOAD_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to download this submission.', 'boldform' ), 403 );
		}

		// Nonce is per entry, so a link for one entry cannot be edited into
		// another and replayed.
		check_admin_referer( self::DOWNLOAD_ACTION . '_' . $entry_id );

		if ( $entry_id <= 0 ) {
			wp_die( esc_html__( 'That submission could not be found.', 'boldform' ), 404 );
		}

		global $wpdb;

		$entries = esc_sql( boldform()->get_entries_table_name() );
		$entry   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT form_id, entry_data_json, created_at FROM `{$entries}` WHERE id = %d", $entry_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( ! $entry ) {
			wp_die( esc_html__( 'That submission could not be found.', 'boldform' ), 404 );
		}

		$forms = esc_sql( boldform()->get_forms_table_name() );
		$form  = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT * FROM `{$forms}` WHERE id = %d", (int) $entry->form_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$entry_data = json_decode( (string) $entry->entry_data_json, true );

		if ( ! $form || ! is_array( $entry_data ) ) {
			wp_die( esc_html__( 'That submission could not be rendered.', 'boldform' ), 404 );
		}

		if ( ! $this->load_library() ) {
			wp_die( esc_html__( 'The PDF library is unavailable on this site.', 'boldform' ), 500 );
		}

		$settings = $this->settings( $form );
		$received = strtotime( (string) $entry->created_at );
		$binary   = $this->render_pdf(
			$form,
			$entry_data,
			$entry_id,
			$settings['password'],
			false !== $received ? $received : null
		);

		if ( '' === $binary ) {
			wp_die( esc_html__( 'The PDF could not be produced.', 'boldform' ), 500 );
		}

		$filename = $this->build_filename( $form, $entry_data, $entry_id, $settings['filename'] ) . '.pdf';

		// Discard anything already buffered — a stray notice printed before this
		// would otherwise be prepended to the binary and corrupt the file.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $binary ) );

		echo $binary; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF.
		exit;
	}

	/* --------------------------------------------------------------------- */
	/* Cleanup                                                                */
	/* --------------------------------------------------------------------- */

	/**
	 * Deletes the PDFs written during this request.
	 *
	 * Fires after Core has sent its notifications, which is the earliest point at
	 * which wp_mail() is guaranteed to have finished reading the file.
	 *
	 * @return void
	 */
	public function cleanup() {
		foreach ( $this->generated as $path ) {
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}

		$this->generated = array();

		// The directory goes too, or every submission would leave an empty one
		// behind for the sweep to find an hour later.
		if ( '' !== $this->request_dir ) {
			$this->remove_directory( $this->request_dir );
			$this->request_dir = '';
		}
	}

	/* --------------------------------------------------------------------- */
	/* Helpers                                                                */
	/* --------------------------------------------------------------------- */

	/**
	 * Cuts a string to a maximum length, respecting multibyte characters.
	 *
	 * @param string $value  Value to cut.
	 * @param int    $length Maximum length.
	 * @return string
	 */
	private function truncate( $value, $length ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return '';
		}

		return function_exists( 'mb_substr' )
			? mb_substr( $value, 0, $length )
			: substr( $value, 0, $length );
	}
}
