<?php
/**
 * Tools > Roster Manager: the latest results, a button to fetch them now, the
 * settings, the changes to apply to the roster page, adding, removing and
 * marking members, and the printable roster.
 *
 * @package W3PIE_Roster_Check
 */

namespace W3PIE\RosterCheck;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen.
 */
final class Admin {

	const SLUG = 'w3pie-roster-check';

	/** What a silent key's Category says. */
	const SILENT_KEY = 'Silent Key';

	/**
	 * Register hooks.
	 */
	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_w3pie_roster_check_fetch', array( __CLASS__, 'handle_fetch' ) );
		add_action( 'admin_post_w3pie_roster_check_apply', array( __CLASS__, 'handle_apply' ) );
		add_action( 'admin_post_w3pie_roster_check_settings', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_post_w3pie_roster_check_add', array( __CLASS__, 'handle_add' ) );
		add_action( 'admin_post_w3pie_roster_check_silent_key', array( __CLASS__, 'handle_silent_key' ) );
		add_action( 'admin_post_w3pie_roster_check_remove', array( __CLASS__, 'handle_remove' ) );
		add_action( 'admin_post_w3pie_roster_check_rename', array( __CLASS__, 'handle_rename' ) );
		add_action( 'admin_post_w3pie_roster_check_print', array( __CLASS__, 'handle_print' ) );
	}

	/**
	 * Add the Tools menu item.
	 */
	public static function menu() {
		add_management_page(
			__( 'Roster Manager', 'w3pie-roster-check' ),
			__( 'Roster Manager', 'w3pie-roster-check' ),
			'edit_pages',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * The roster page: the one chosen in settings, or the page at
	 * /membership-roster/.
	 *
	 * @return \WP_Post|null
	 */
	public static function roster_page() {
		$id   = (int) get_option( 'w3pie_roster_check_roster_page', 0 );
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || 'page' !== $post->post_type ) {
			$post = get_page_by_path( 'membership-roster' );
		}
		return $post instanceof \WP_Post ? $post : null;
	}

	/**
	 * Address of this screen, with an optional notice key.
	 *
	 * @param string $notice Notice key.
	 * @return string
	 */
	private static function url( $notice = '' ) {
		$url = admin_url( 'tools.php?page=' . self::SLUG );
		return '' === $notice ? $url : add_query_arg( 'w3pie_notice', $notice, $url );
	}

	/**
	 * "Check for new results now".
	 */
	public static function handle_fetch() {
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_die( esc_html__( 'You can\'t do that.', 'w3pie-roster-check' ), 403 );
		}
		check_admin_referer( 'w3pie_roster_check_fetch' );
		$result = Results::fetch();
		wp_safe_redirect( self::url( is_wp_error( $result ) ? 'fetch_failed' : 'fetched' ) );
		exit;
	}

	/**
	 * Save the settings.
	 */
	public static function handle_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can\'t do that.', 'w3pie-roster-check' ), 403 );
		}
		check_admin_referer( 'w3pie_roster_check_settings' );
		$page = isset( $_POST['roster_page'] ) ? absint( wp_unslash( $_POST['roster_page'] ) ) : 0;
		update_option( 'w3pie_roster_check_roster_page', $page, false );
		$url = isset( $_POST['results_url'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['results_url'] ) ), array( 'https' ) ) : '';
		update_option( 'w3pie_roster_check_url', $url === Results::DEFAULT_URL ? '' : $url, false );
		wp_safe_redirect( self::url( 'saved' ) );
		exit;
	}

	/**
	 * Apply the ticked changes to the roster page.
	 */
	public static function handle_apply() {
		check_admin_referer( 'w3pie_roster_check_apply' );
		$page = self::roster_page();
		if ( ! $page || ! current_user_can( 'edit_post', $page->ID ) ) {
			wp_die( esc_html__( 'You can\'t edit the roster page.', 'w3pie-roster-check' ), 403 );
		}
		$results = Results::stored();
		$seen    = isset( $_POST['generated'] ) ? sanitize_text_field( wp_unslash( $_POST['generated'] ) ) : '';
		if ( empty( $results['generated'] ) || $seen !== $results['generated'] ) {
			// New results arrived after the screen was drawn: show them first.
			wp_safe_redirect( self::url( 'results_changed' ) );
			exit;
		}
		$all     = isset( $results['edits'] ) ? $results['edits'] : array();
		$picked  = isset( $_POST['edits'] ) && is_array( $_POST['edits'] ) ? array_map( 'absint', wp_unslash( $_POST['edits'] ) ) : array();
		$edits   = array();
		foreach ( $picked as $n ) {
			if ( isset( $all[ $n ] ) ) {
				$edits[ $n ] = $all[ $n ];
			}
		}
		if ( ! $edits ) {
			wp_safe_redirect( self::url( 'none_picked' ) );
			exit;
		}
		$out     = Roster_Table::apply( $page->post_content, $edits, $all );
		$applied = 0;
		foreach ( $out['results'] as $r ) {
			$applied += 'applied' === $r['status'] ? 1 : 0;
		}
		if ( $applied ) {
			// Saved as a normal edit, so the page keeps a revision to go back to.
			wp_update_post(
				array(
					'ID'           => $page->ID,
					'post_content' => wp_slash( $out['content'] ),
				)
			);
			do_action( 'litespeed_purge_post', $page->ID );
		}
		set_transient( 'w3pie_roster_check_applied_' . get_current_user_id(), array( 'applied' => $applied, 'results' => $out['results'], 'edits' => $edits ), 300 );
		wp_safe_redirect( self::url( 'applied' ) );
		exit;
	}

	/**
	 * Save new roster page content as a normal edit (the page keeps a
	 * revision) and clear the page from LiteSpeed's cache.
	 *
	 * @param \WP_Post $page    Roster page.
	 * @param string   $content New content.
	 */
	private static function save_roster( $page, $content ) {
		wp_update_post(
			array(
				'ID'           => $page->ID,
				'post_content' => wp_slash( $content ),
			)
		);
		do_action( 'litespeed_purge_post', $page->ID );
	}

	/**
	 * The roster page, after checking the nonce and that the user may edit it.
	 *
	 * @param string $nonce Nonce action.
	 * @return \WP_Post
	 */
	private static function editable_roster( $nonce ) {
		check_admin_referer( $nonce );
		$page = self::roster_page();
		if ( ! $page || ! current_user_can( 'edit_post', $page->ID ) ) {
			wp_die( esc_html__( 'You can\'t edit the roster page.', 'w3pie-roster-check' ), 403 );
		}
		return $page;
	}

	/**
	 * Remember a message for the next screen.
	 *
	 * @param string $type    success, warning or error.
	 * @param string $message Text.
	 */
	private static function flash( $type, $message ) {
		set_transient(
			'w3pie_roster_check_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			300
		);
	}

	/**
	 * Add a member to the roster page.
	 */
	public static function handle_add() {
		$page   = self::editable_roster( 'w3pie_roster_check_add' );
		$fields = isset( $_POST['member'] ) && is_array( $_POST['member'] ) ? wp_unslash( $_POST['member'] ) : array();
		$values = array();
		foreach ( $fields as $heading => $value ) {
			if ( is_string( $heading ) && is_scalar( $value ) ) {
				$values[ strtolower( sanitize_text_field( $heading ) ) ] = sanitize_text_field( (string) $value );
			}
		}
		foreach ( array( 'call', 'call sign', 'callsign', 'gmrs' ) as $h ) {
			if ( isset( $values[ $h ] ) ) {
				$values[ $h ] = strtoupper( preg_replace( '/\s+/', '', $values[ $h ] ) );
			}
		}
		$out = Roster_Table::add_row( $page->post_content, $values );
		if ( '' !== $out['error'] ) {
			/* translators: %s: reason */
			self::flash( 'error', sprintf( __( 'The member wasn\'t added: %s.', 'w3pie-roster-check' ), $out['error'] ) );
		} else {
			self::save_roster( $page, $out['content'] );
			$name = trim( ( isset( $values['first'] ) ? $values['first'] : '' ) . ' ' . ( isset( $values['last'] ) ? $values['last'] : '' ) );
			/* translators: %s: member name */
			self::flash( 'success', sprintf( __( 'Added %s to the roster page. The next weekly check will verify their call sign and class with the FCC.', 'w3pie-roster-check' ), $name ) );
		}
		wp_safe_redirect( self::url( 'flash' ) );
		exit;
	}

	/**
	 * Mark a member as a silent key: their Category becomes "Silent Key".
	 */
	public static function handle_silent_key() {
		$page  = self::editable_roster( 'w3pie_roster_check_silent_key' );
		$pick  = isset( $_POST['member'] ) ? sanitize_text_field( wp_unslash( $_POST['member'] ) ) : '';
		$table = Roster_Table::find( $page->post_content );
		$heads = $table ? Roster_Table::class_heading( $table ) : '';
		$m     = null;
		// The member is named by last|first, so a page edited meanwhile can't
		// shift the choice onto someone else.
		foreach ( Roster_Table::members( $page->post_content ) as $row ) {
			if ( Roster_Table::key( $row['_last'] ) . '|' . Roster_Table::key( $row['_first'] ) === $pick ) {
				$m = $row;
				break;
			}
		}
		if ( null === $m || '' === $heads ) {
			self::flash( 'error', __( 'No member was chosen, or the roster has no Category column, so nothing changed.', 'w3pie-roster-check' ) );
			wp_safe_redirect( self::url( 'flash' ) );
			exit;
		}
		$out = Roster_Table::apply(
			$page->post_content,
			array(
				array(
					'last'   => $m['_last'],
					'first'  => $m['_first'],
					'column' => $heads,
					'from'   => $m[ $heads ],
					'to'     => self::SILENT_KEY,
				),
			)
		);
		$name = trim( $m['_first'] . ' ' . $m['_last'] );
		if ( 'applied' === $out['results'][0]['status'] ) {
			self::save_roster( $page, $out['content'] );
			/* translators: %s: member name */
			self::flash( 'success', sprintf( __( 'Marked %s as a Silent Key. The weekly check no longer checks their license.', 'w3pie-roster-check' ), $name ) );
		} else {
			/* translators: 1: member name, 2: reason */
			self::flash( 'error', sprintf( __( '%1$s wasn\'t changed: %2$s.', 'w3pie-roster-check' ), $name, $out['results'][0]['reason'] ) );
		}
		wp_safe_redirect( self::url( 'flash' ) );
		exit;
	}

	/**
	 * Remove a member's row from the roster page.
	 */
	public static function handle_remove() {
		$page = self::editable_roster( 'w3pie_roster_check_remove' );
		$pick = isset( $_POST['member'] ) ? sanitize_text_field( wp_unslash( $_POST['member'] ) ) : '';
		$sure = ! empty( $_POST['confirm'] );
		$call = '';
		foreach ( Roster_Table::choices( $page->post_content ) as $m ) {
			if ( $m['_pick'] === $pick ) {
				$call = self::call_of( $m );
				break;
			}
		}
		$seen = isset( $_POST['call'] ) ? sanitize_text_field( wp_unslash( $_POST['call'] ) ) : '';
		if ( '' === $pick || ! $sure ) {
			self::flash( 'error', __( 'Nobody was removed. Choose a member and tick the box to confirm.', 'w3pie-roster-check' ) );
			wp_safe_redirect( self::url( 'flash' ) );
			exit;
		}
		$out = Roster_Table::remove_row( $page->post_content, $pick, '' !== $seen ? $seen : $call );
		if ( '' !== $out['error'] ) {
			/* translators: 1: member name, 2: reason */
			self::flash( 'error', sprintf( __( '%1$s wasn\'t removed: %2$s.', 'w3pie-roster-check' ), '' !== $out['name'] ? $out['name'] : __( 'The member', 'w3pie-roster-check' ), $out['error'] ) );
		} else {
			self::save_roster( $page, $out['content'] );
			/* translators: %s: member name */
			self::flash( 'success', sprintf( __( 'Removed %s from the roster page. If that was a mistake, the page\'s previous revision has them (Pages > Membership Roster > Revisions).', 'w3pie-roster-check' ), $out['name'] ) );
		}
		wp_safe_redirect( self::url( 'flash' ) );
		exit;
	}

	/**
	 * Correct a member's name on the roster page.
	 */
	public static function handle_rename() {
		$page  = self::editable_roster( 'w3pie_roster_check_rename' );
		$pick  = isset( $_POST['member'] ) ? sanitize_text_field( wp_unslash( $_POST['member'] ) ) : '';
		$last  = isset( $_POST['last'] ) ? sanitize_text_field( wp_unslash( $_POST['last'] ) ) : '';
		$first = isset( $_POST['first'] ) ? sanitize_text_field( wp_unslash( $_POST['first'] ) ) : '';
		$seen  = isset( $_POST['call'] ) ? sanitize_text_field( wp_unslash( $_POST['call'] ) ) : '';
		if ( '' === $pick ) {
			self::flash( 'error', __( 'No member was chosen, so nothing changed.', 'w3pie-roster-check' ) );
			wp_safe_redirect( self::url( 'flash' ) );
			exit;
		}
		$out = Roster_Table::rename( $page->post_content, $pick, $last, $first, $seen );
		$new = trim( $first . ' ' . $last );
		if ( '' !== $out['error'] ) {
			/* translators: 1: member name, 2: reason */
			self::flash( 'error', sprintf( __( '%1$s\'s name wasn\'t changed: %2$s.', 'w3pie-roster-check' ), '' !== $out['name'] ? $out['name'] : __( 'The member', 'w3pie-roster-check' ), $out['error'] ) );
		} elseif ( ! $out['changed'] ) {
			/* translators: %s: member name */
			self::flash( 'warning', sprintf( __( 'The roster already says %s, so nothing changed.', 'w3pie-roster-check' ), $new ) );
		} else {
			self::save_roster( $page, $out['content'] );
			/* translators: 1: old name, 2: new name */
			self::flash( 'success', sprintf( __( 'Changed %1$s to %2$s on the roster page.', 'w3pie-roster-check' ), $out['name'], $new ) );
		}
		wp_safe_redirect( self::url( 'flash' ) );
		exit;
	}

	/**
	 * The member's call sign, from whichever Call column the roster has.
	 *
	 * @param array $m Member row.
	 * @return string
	 */
	private static function call_of( array $m ) {
		foreach ( Roster_Table::CALL_HEADINGS as $h ) {
			if ( isset( $m[ $h ] ) ) {
				return $m[ $h ];
			}
		}
		return '';
	}

	/**
	 * Send the printable roster PDF.
	 */
	public static function handle_print() {
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_die( esc_html__( 'You can\'t do that.', 'w3pie-roster-check' ), 403 );
		}
		check_admin_referer( 'w3pie_roster_check_print' );
		$page = self::roster_page();
		if ( ! $page ) {
			wp_die( esc_html__( 'The roster page wasn\'t found. Choose it under Settings on Tools > Roster Manager.', 'w3pie-roster-check' ), 404 );
		}
		require_once __DIR__ . '/pdf/class-pdf-document.php';
		require_once __DIR__ . '/class-roster-print.php';
		$pdf  = ( new Roster_Print( $page->post_content, self::print_brand() ) )->render();
		$name = 'w3pie-roster-' . wp_date( 'Y-m-d' ) . '.pdf';
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="' . $name . '"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput -- PDF bytes.
		exit;
	}

	/**
	 * Club name, call sign, place and logo for the printed roster. These come
	 * from the W3PIE Games plugin's print settings when it is installed, so
	 * the roster matches the printed crossword; otherwise from the site.
	 *
	 * @return array
	 */
	public static function print_brand() {
		$games = get_option( 'w3pie_games_settings', array() );
		$games = is_array( $games ) ? $games : array();
		$pick  = static function ( $key, $fallback ) use ( $games ) {
			return isset( $games[ $key ] ) && '' !== trim( (string) $games[ $key ] ) ? trim( (string) $games[ $key ] ) : $fallback;
		};
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$ids  = array();
		$logo = $pick( 'print_logo_url', '' );
		if ( '' !== $logo ) {
			$ids[] = (int) attachment_url_to_postid( $logo );
		}
		$ids[] = (int) get_theme_mod( 'custom_logo' );
		$ids[] = (int) get_option( 'site_icon' );
		$file  = '';
		foreach ( $ids as $id ) {
			$path = $id > 0 ? get_attached_file( $id ) : '';
			if ( $path && preg_match( '/\.(jpe?g|png)$/i', $path ) && is_readable( $path ) ) {
				$file = $path;
				break;
			}
		}
		return array(
			'club'  => $pick( 'print_club_name', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'call'  => $pick( 'print_call_sign', 'W3PIE' ),
			'place' => $pick( 'print_place', '' ),
			'site'  => preg_replace( '/^www\./i', '', $host ),
			'logo'  => $file,
			'date'  => wp_date( get_option( 'date_format', 'F j, Y' ) ),
		);
	}

	/**
	 * Draw the screen.
	 */
	public static function render() {
		if ( ! current_user_can( 'edit_pages' ) ) {
			return;
		}
		$results = Results::stored();
		$status  = get_option( Results::STATUS, array() );
		$status  = is_array( $status ) ? $status : array();
		$page    = self::roster_page();
		$report  = (int) get_option( Report_Page::OPTION, 0 );
		echo '<div class="wrap"><h1>' . esc_html__( 'Roster Manager', 'w3pie-roster-check' ) . '</h1>';

		self::notice();

		echo '<p>' . esc_html__( 'Every Monday a check on GitHub compares the membership roster with the FCC\'s license data. This screen shows its latest results, which are also on a private page that only signed-in editors and administrators can see. Nothing on the roster page changes until you apply it below.', 'w3pie-roster-check' ) . '</p>';

		echo '<p>';
		if ( ! empty( $status['fetched'] ) ) {
			/* translators: %s: time ago */
			echo esc_html( sprintf( __( 'Results last fetched %s ago.', 'w3pie-roster-check' ), human_time_diff( (int) $status['fetched'] ) ) ) . ' ';
		}
		if ( ! empty( $results['generated'] ) ) {
			/* translators: %s: date */
			echo esc_html( sprintf( __( 'The check ran on %s.', 'w3pie-roster-check' ), substr( $results['generated'], 0, 10 ) ) ) . ' ';
		}
		if ( $report && get_post( $report ) ) {
			echo '<a href="' . esc_url( get_permalink( $report ) ) . '">' . esc_html__( 'Open the private AA Roster Changes page', 'w3pie-roster-check' ) . '</a>';
		}
		$csv = Results::roster_csv_links();
		if ( $csv && ! empty( $results['generated'] ) ) {
			echo ' &middot; ' . esc_html__( 'Updated roster:', 'w3pie-roster-check' ) . ' <a href="' . esc_url( $csv['view'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'view roster.csv on GitHub', 'w3pie-roster-check' ) . '</a> ' . esc_html__( 'or', 'w3pie-roster-check' ) . ' <a href="' . esc_url( $csv['download'] ) . '">' . esc_html__( 'download it', 'w3pie-roster-check' ) . '</a>';
		}
		echo '</p>';
		if ( ! empty( $status['error'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $status['error'] ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'w3pie_roster_check_fetch' );
		echo '<input type="hidden" name="action" value="w3pie_roster_check_fetch">';
		submit_button( __( 'Check for new results now', 'w3pie-roster-check' ), 'secondary', 'submit', false );
		echo '</form>';

		self::render_print( $page );
		self::render_apply( $results, $page );
		if ( $page && current_user_can( 'edit_post', $page->ID ) ) {
			self::render_add( $page );
			self::render_rename( $page );
			self::render_remove( $page );
			self::render_silent_key( $page );
		}

		echo '<h2>' . esc_html__( 'Latest results', 'w3pie-roster-check' ) . '</h2>';
		$html = Report_Page::render( $results, '', Results::roster_csv_links() );
		echo wp_kses_post( preg_replace( '#<!-- /?wp:html -->#', '', $html ) );

		if ( current_user_can( 'manage_options' ) ) {
			self::render_settings( $page );
		}
		echo '</div>';
	}

	/**
	 * The notice after an action.
	 */
	private static function notice() {
		$key = isset( $_GET['w3pie_notice'] ) ? sanitize_key( wp_unslash( $_GET['w3pie_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- display only.
		$messages = array(
			'fetched'      => array( 'success', __( 'Fetched the latest results.', 'w3pie-roster-check' ) ),
			'fetch_failed' => array( 'error', __( 'Couldn\'t fetch the results. The reason is below.', 'w3pie-roster-check' ) ),
			'saved'        => array( 'success', __( 'Settings saved.', 'w3pie-roster-check' ) ),
			'none_picked'  => array( 'warning', __( 'No changes were ticked, so the roster page wasn\'t changed.', 'w3pie-roster-check' ) ),
			'results_changed' => array( 'warning', __( 'New results arrived, so nothing was changed. Look over the list below and apply again.', 'w3pie-roster-check' ) ),
		);
		if ( isset( $messages[ $key ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $messages[ $key ][0] ), esc_html( $messages[ $key ][1] ) );
		}
		if ( 'flash' === $key ) {
			$flash = get_transient( 'w3pie_roster_check_flash_' . get_current_user_id() );
			if ( is_array( $flash ) ) {
				delete_transient( 'w3pie_roster_check_flash_' . get_current_user_id() );
				printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $flash['type'] ), esc_html( $flash['message'] ) );
			}
		}
		if ( 'applied' === $key ) {
			$done = get_transient( 'w3pie_roster_check_applied_' . get_current_user_id() );
			if ( is_array( $done ) ) {
				delete_transient( 'w3pie_roster_check_applied_' . get_current_user_id() );
				/* translators: %d: number of changes */
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( _n( 'Applied %d change to the roster page. The page keeps a revision, so it can be undone from its Revisions.', 'Applied %d changes to the roster page. The page keeps a revision, so they can be undone from its Revisions.', $done['applied'], 'w3pie-roster-check' ), $done['applied'] ) ) . '</p>';
				$skipped = array();
				foreach ( $done['results'] as $n => $r ) {
					if ( 'applied' !== $r['status'] && isset( $done['edits'][ $n ] ) ) {
						$e         = $done['edits'][ $n ];
						$skipped[] = '<li>' . esc_html( trim( $e['first'] . ' ' . $e['last'] ) . ', ' . $e['column'] . ': ' . $r['reason'] ) . '</li>';
					}
				}
				if ( $skipped ) {
					echo '<p>' . esc_html__( 'Not changed:', 'w3pie-roster-check' ) . '</p><ul>' . implode( '', $skipped ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
				}
				echo '</div>';
			}
		}
	}

	/**
	 * The list of changes to apply, each with a tick box.
	 *
	 * @param array         $results Stored results.
	 * @param \WP_Post|null $page    Roster page.
	 */
	private static function render_apply( $results, $page ) {
		echo '<h2>' . esc_html__( 'Changes for the roster page', 'w3pie-roster-check' ) . '</h2>';
		$edits = isset( $results['edits'] ) ? $results['edits'] : array();
		if ( ! $edits ) {
			echo '<p>' . esc_html__( 'The latest results have no changes for the roster page.', 'w3pie-roster-check' ) . '</p>';
			return;
		}
		if ( ! $page ) {
			echo '<p>' . esc_html__( 'Choose the roster page in the settings below to apply changes.', 'w3pie-roster-check' ) . '</p>';
			return;
		}
		// Try them on the page as it is now, to show which would apply.
		$preview = Roster_Table::apply( $page->post_content, $edits );
		$can     = current_user_can( 'edit_post', $page->ID );
		echo '<p>';
		/* translators: %s: page title */
		echo esc_html( sprintf( __( 'Roster page: %s.', 'w3pie-roster-check' ), get_the_title( $page ) ) ) . ' ';
		echo esc_html__( 'Nothing is ticked to start with. Only the ticked cells change, and only while they still hold the value the check saw.', 'w3pie-roster-check' );
		echo '</p>';
		if ( in_array( 'name', array_column( $edits, 'group' ), true ) ) {
			echo '<p>' . esc_html__( 'Name corrections use the FCC\'s spelling, and the FCC is sometimes the one that\'s wrong. Tick only the ones you know are right; any other name can be fixed by hand under "Fix a name" below.', 'w3pie-roster-check' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'w3pie_roster_check_apply' );
		echo '<input type="hidden" name="action" value="w3pie_roster_check_apply">';
		echo '<input type="hidden" name="generated" value="' . esc_attr( isset( $results['generated'] ) ? $results['generated'] : '' ) . '">';
		self::render_tick_tools( $edits, $preview['results'], $can );
		echo '<table class="widefat striped" id="w3pie-roster-edits"><thead><tr><th style="width:2em"></th><th>' . esc_html__( 'Change', 'w3pie-roster-check' ) . '</th><th>' . esc_html__( 'Member', 'w3pie-roster-check' ) . '</th><th>' . esc_html__( 'Column', 'w3pie-roster-check' ) . '</th><th>' . esc_html__( 'Now', 'w3pie-roster-check' ) . '</th><th>' . esc_html__( 'Change to', 'w3pie-roster-check' ) . '</th><th>' . esc_html__( 'Status', 'w3pie-roster-check' ) . '</th></tr></thead><tbody>';
		$ready = 0;
		foreach ( $edits as $n => $e ) {
			$r  = $preview['results'][ $n ];
			$ok = 'applied' === $r['status'];
			$ready += $ok ? 1 : 0;
			echo '<tr><td>';
			if ( $ok && $can ) {
				echo '<input type="checkbox" name="edits[]" value="' . esc_attr( $n ) . '" data-group="' . esc_attr( $e['group'] ) . '" aria-label="' . esc_attr( trim( $e['first'] . ' ' . $e['last'] ) . ' ' . $e['column'] ) . '">';
			}
			echo '</td><td>' . esc_html( isset( Results::GROUPS[ $e['group'] ] ) ? Results::GROUPS[ $e['group'] ] : '' ) . '</td>';
			echo '<td>' . esc_html( trim( $e['first'] . ' ' . $e['last'] ) ) . '</td>';
			echo '<td>' . esc_html( $e['column'] ) . '</td>';
			echo '<td>' . ( '' === $e['from'] ? '<em>' . esc_html__( 'empty', 'w3pie-roster-check' ) . '</em>' : esc_html( $e['from'] ) ) . '</td>';
			echo '<td>' . esc_html( $e['to'] ) . '</td>';
			if ( $ok ) {
				$label = __( 'Ready', 'w3pie-roster-check' );
			} elseif ( 'done' === $r['status'] ) {
				$label = __( 'Already done', 'w3pie-roster-check' );
			} else {
				/* translators: %s: reason */
				$label = sprintf( __( 'Can\'t apply: %s', 'w3pie-roster-check' ), $r['reason'] );
			}
			echo '<td>' . esc_html( $label ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $ready && $can ) {
			echo '<p>';
			submit_button( __( 'Apply ticked changes to the roster page', 'w3pie-roster-check' ), 'primary', 'submit', false );
			echo '</p>';
		}
		echo '</form>';
	}

	/**
	 * Buttons to tick or untick every change, and a box for each kind of
	 * change (new call signs, class changes, GMRS) that ticks or unticks all
	 * of that kind.
	 *
	 * @param array $edits   Edits.
	 * @param array $results Preview results, by edit.
	 * @param bool  $can     Can the user edit the roster page.
	 */
	private static function render_tick_tools( $edits, $results, $can ) {
		$counts = array();
		foreach ( $edits as $n => $e ) {
			if ( 'applied' === $results[ $n ]['status'] ) {
				$counts[ $e['group'] ] = isset( $counts[ $e['group'] ] ) ? $counts[ $e['group'] ] + 1 : 1;
			}
		}
		if ( ! $can || ! $counts ) {
			return;
		}
		echo '<p class="w3pie-tick-tools">';
		echo '<button type="button" class="button" data-tick="all">' . esc_html__( 'Tick all', 'w3pie-roster-check' ) . '</button> ';
		echo '<button type="button" class="button" data-tick="none">' . esc_html__( 'Untick all', 'w3pie-roster-check' ) . '</button>';
		echo '<span class="w3pie-tick-count" aria-live="polite" style="margin-left:1em"></span><br>';
		foreach ( Results::GROUPS as $group => $label ) {
			if ( isset( $counts[ $group ] ) ) {
				echo '<label style="margin-right:1.5em;display:inline-block;margin-top:.5em"><input type="checkbox" data-tick-group="' . esc_attr( $group ) . '"> ' . esc_html( $label . ' (' . $counts[ $group ] . ')' ) . '</label>';
			}
		}
		echo '</p>';
		?>
<script>
document.addEventListener( 'DOMContentLoaded', function () {
	var table = document.getElementById( 'w3pie-roster-edits' );
	if ( ! table ) { return; }
	var boxes  = Array.prototype.slice.call( table.querySelectorAll( 'input[name="edits[]"]' ) );
	var groups = Array.prototype.slice.call( document.querySelectorAll( '.w3pie-tick-tools [data-tick-group]' ) );
	var count  = document.querySelector( '.w3pie-tick-count' );
	function inGroup( g ) {
		return boxes.filter( function ( b ) { return b.getAttribute( 'data-group' ) === g; } );
	}
	// Show each kind's box as ticked, unticked or partly ticked, and the total.
	function show() {
		groups.forEach( function ( box ) {
			var members = inGroup( box.getAttribute( 'data-tick-group' ) );
			var on = members.filter( function ( b ) { return b.checked; } ).length;
			box.checked = on > 0 && on === members.length;
			box.indeterminate = on > 0 && on < members.length;
		} );
		count.textContent = boxes.filter( function ( b ) { return b.checked; } ).length + ' of ' + boxes.length + ' ticked';
	}
	document.querySelectorAll( '.w3pie-tick-tools [data-tick]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			var on = 'all' === button.getAttribute( 'data-tick' );
			boxes.forEach( function ( b ) { b.checked = on; } );
			show();
		} );
	} );
	groups.forEach( function ( box ) {
		box.addEventListener( 'change', function () {
			inGroup( box.getAttribute( 'data-tick-group' ) ).forEach( function ( b ) { b.checked = box.checked; } );
			show();
		} );
	} );
	boxes.forEach( function ( b ) { b.addEventListener( 'change', show ); } );
	show();
} );
</script>
		<?php
	}

	/**
	 * The "Add a member" form, with a field for each column of the roster.
	 *
	 * @param \WP_Post $page Roster page.
	 */
	private static function render_add( $page ) {
		$table = Roster_Table::find( $page->post_content );
		if ( null === $table ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Add a member', 'w3pie-roster-check' ) . '</h2>';
		echo '<p>' . esc_html__( 'Adds a row to the roster table in alphabetical order. The next weekly check verifies the call sign and class with the FCC.', 'w3pie-roster-check' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'w3pie_roster_check_add' );
		echo '<input type="hidden" name="action" value="w3pie_roster_check_add">';
		echo '<table class="form-table" role="presentation">';
		$class = Roster_Table::class_heading( $table );
		foreach ( Roster_Table::heading_names( $table ) as $i => $label ) {
			$key = strtolower( $label );
			if ( '#' === $key || '' === $key ) {
				continue;
			}
			$id    = 'w3pie-add-' . $i;
			$extra = in_array( $key, array( 'last', 'name' ), true ) ? ' required' : '';
			$extra .= $key === $class ? ' list="w3pie-classes"' : '';
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
			echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="member[' . esc_attr( $key ) . ']"' . $extra . '>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attributes.
			echo '</td></tr>';
		}
		echo '</table>';
		echo '<datalist id="w3pie-classes">';
		foreach ( array( 'Technician', 'General', 'Extra', 'Advanced', 'Novice', 'Family member' ) as $option ) {
			echo '<option value="' . esc_attr( $option ) . '">';
		}
		echo '</datalist>';
		submit_button( __( 'Add to the roster page', 'w3pie-roster-check' ), 'secondary' );
		echo '</form>';
	}

	/**
	 * The "Print the roster" button: a PDF handout of the roster page as it
	 * stands now.
	 *
	 * @param \WP_Post|null $page Roster page.
	 */
	private static function render_print( $page ) {
		if ( ! $page ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=w3pie_roster_check_print' ), 'w3pie_roster_check_print' );
		echo '<h2>' . esc_html__( 'Print the roster', 'w3pie-roster-check' ) . '</h2>';
		echo '<p>' . esc_html__( 'A PDF handout of the roster page as it is now, with the club\'s name and logo, ready to print and pass out. Silent keys are listed together at the end.', 'w3pie-roster-check' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Print roster (PDF)', 'w3pie-roster-check' ) . '</a></p>';
	}

	/**
	 * The "Fix a name" form: pick a member, and their Last and First names
	 * fill in to be corrected.
	 *
	 * @param \WP_Post $page Roster page.
	 */
	private static function render_rename( $page ) {
		$members = Roster_Table::choices( $page->post_content );
		if ( ! $members ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Fix a name', 'w3pie-roster-check' ) . '</h2>';
		echo '<p>' . esc_html__( 'Corrects how a member\'s name is spelled on the roster page. Pick the member, change the name, and save. The page keeps a revision.', 'w3pie-roster-check' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="w3pie-rename-form">';
		wp_nonce_field( 'w3pie_roster_check_rename' );
		echo '<input type="hidden" name="action" value="w3pie_roster_check_rename">';
		echo '<input type="hidden" name="call" id="w3pie-rename-call" value="">';
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="w3pie-rename-member">' . esc_html__( 'Member', 'w3pie-roster-check' ) . '</label></th><td>';
		echo '<select name="member" id="w3pie-rename-member" required><option value="">' . esc_html__( 'Choose a member', 'w3pie-roster-check' ) . '</option>';
		foreach ( $members as $m ) {
			$call  = self::call_of( $m );
			$label = $m['_last'] . ', ' . $m['_first'] . ( '' !== $call ? ' (' . $call . ')' : '' );
			echo '<option value="' . esc_attr( $m['_pick'] ) . '" data-call="' . esc_attr( $call ) . '" data-last="' . esc_attr( $m['_last'] ) . '" data-first="' . esc_attr( $m['_first'] ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="w3pie-rename-last">' . esc_html__( 'Last name', 'w3pie-roster-check' ) . '</label></th><td><input type="text" class="regular-text" id="w3pie-rename-last" name="last" required></td></tr>';
		echo '<tr><th scope="row"><label for="w3pie-rename-first">' . esc_html__( 'First name', 'w3pie-roster-check' ) . '</label></th><td><input type="text" class="regular-text" id="w3pie-rename-first" name="first"></td></tr>';
		echo '</table>';
		submit_button( __( 'Save the name on the roster page', 'w3pie-roster-check' ), 'secondary' );
		echo '</form>';
		?>
<script>
document.addEventListener( 'DOMContentLoaded', function () {
	var pick = document.getElementById( 'w3pie-rename-member' );
	if ( ! pick ) {
		return;
	}
	pick.addEventListener( 'change', function () {
		var opt = pick.options[ pick.selectedIndex ];
		var get = function ( name ) { return opt ? ( opt.getAttribute( 'data-' + name ) || '' ) : ''; };
		document.getElementById( 'w3pie-rename-call' ).value = get( 'call' );
		document.getElementById( 'w3pie-rename-last' ).value = get( 'last' );
		document.getElementById( 'w3pie-rename-first' ).value = get( 'first' );
	} );
} );
</script>
		<?php
	}

	/**
	 * The "Remove a member" form, with a box to tick before it works.
	 *
	 * @param \WP_Post $page Roster page.
	 */
	private static function render_remove( $page ) {
		$members = Roster_Table::choices( $page->post_content );
		if ( ! $members ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Remove a member', 'w3pie-roster-check' ) . '</h2>';
		echo '<p>' . esc_html__( 'Takes the member\'s row off the roster page and renumbers the rest. The page keeps a revision, so a removal can be undone from the page\'s Revisions. To keep someone who has passed away on the roster, mark them as a silent key instead.', 'w3pie-roster-check' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="w3pie-remove-form">';
		wp_nonce_field( 'w3pie_roster_check_remove' );
		echo '<input type="hidden" name="action" value="w3pie_roster_check_remove">';
		echo '<input type="hidden" name="call" id="w3pie-remove-call" value="">';
		echo '<p><select name="member" id="w3pie-remove-member" required><option value="">' . esc_html__( 'Choose a member', 'w3pie-roster-check' ) . '</option>';
		foreach ( $members as $m ) {
			$call  = self::call_of( $m );
			$label = $m['_last'] . ', ' . $m['_first'] . ( '' !== $call ? ' (' . $call . ')' : '' );
			echo '<option value="' . esc_attr( $m['_pick'] ) . '" data-call="' . esc_attr( $call ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'Yes, remove this member from the roster page', 'w3pie-roster-check' ) . '</label></p>';
		submit_button( __( 'Remove from the roster page', 'w3pie-roster-check' ), 'delete', 'submit', false );
		echo '</form>';
		?>
<script>
document.addEventListener( 'DOMContentLoaded', function () {
	var form = document.getElementById( 'w3pie-remove-form' );
	var pick = document.getElementById( 'w3pie-remove-member' );
	if ( ! form || ! pick ) {
		return;
	}
	pick.addEventListener( 'change', function () {
		var opt = pick.options[ pick.selectedIndex ];
		document.getElementById( 'w3pie-remove-call' ).value = opt ? ( opt.getAttribute( 'data-call' ) || '' ) : '';
	} );
	form.addEventListener( 'submit', function ( e ) {
		var opt = pick.options[ pick.selectedIndex ];
		if ( ! opt || ! opt.value || ! window.confirm( <?php echo wp_json_encode( __( 'Remove this member from the roster page?', 'w3pie-roster-check' ) ); ?> + '\n\n' + opt.text ) ) {
			e.preventDefault();
		}
	} );
} );
</script>
		<?php
	}

	/**
	 * The "Mark a silent key" form.
	 *
	 * @param \WP_Post $page Roster page.
	 */
	private static function render_silent_key( $page ) {
		$table = Roster_Table::find( $page->post_content );
		$class = $table ? Roster_Table::class_heading( $table ) : '';
		if ( '' === $class ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Mark a silent key', 'w3pie-roster-check' ) . '</h2>';
		echo '<p>' . esc_html__( 'Sets the member\'s Category to "Silent Key". They stay on the roster, and the weekly check stops checking their license.', 'w3pie-roster-check' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'w3pie_roster_check_silent_key' );
		echo '<input type="hidden" name="action" value="w3pie_roster_check_silent_key">';
		echo '<select name="member" id="w3pie-sk-member" required><option value="">' . esc_html__( 'Choose a member', 'w3pie-roster-check' ) . '</option>';
		foreach ( Roster_Table::members( $page->post_content ) as $n => $m ) {
			if ( 0 === strcasecmp( $m[ $class ], self::SILENT_KEY ) ) {
				continue;
			}
			$call  = isset( $m['call'] ) ? $m['call'] : ( isset( $m['call sign'] ) ? $m['call sign'] : '' );
			$label = $m['_last'] . ', ' . $m['_first'] . ( '' !== $call ? ' (' . $call . ')' : '' );
			echo '<option value="' . esc_attr( Roster_Table::key( $m['_last'] ) . '|' . Roster_Table::key( $m['_first'] ) ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select> ';
		submit_button( __( 'Mark as Silent Key', 'w3pie-roster-check' ), 'secondary', 'submit', false, array( 'onclick' => "return confirm('" . esc_js( __( 'Mark this member as a Silent Key on the roster page?', 'w3pie-roster-check' ) ) . "');" ) );
		echo '</form>';
	}

	/**
	 * The settings form.
	 *
	 * @param \WP_Post|null $page Roster page.
	 */
	private static function render_settings( $page ) {
		echo '<h2>' . esc_html__( 'Settings', 'w3pie-roster-check' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'w3pie_roster_check_settings' );
		echo '<input type="hidden" name="action" value="w3pie_roster_check_settings">';
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="w3pie-roster-page">' . esc_html__( 'Roster page', 'w3pie-roster-check' ) . '</label></th><td>';
		wp_dropdown_pages(
			array(
				'name'              => 'roster_page',
				'id'                => 'w3pie-roster-page',
				'selected'          => $page ? $page->ID : 0,
				'show_option_none'  => __( '(the page at /membership-roster/)', 'w3pie-roster-check' ),
				'option_none_value' => 0,
				'post_status'       => array( 'publish', 'private' ),
			)
		);
		echo '</td></tr><tr><th scope="row"><label for="w3pie-results-url">' . esc_html__( 'Results file', 'w3pie-roster-check' ) . '</label></th><td>';
		echo '<input type="url" class="large-text code" id="w3pie-results-url" name="results_url" value="' . esc_attr( Results::url() ) . '">';
		echo '<p class="description">' . esc_html__( 'Where the GitHub check publishes its results. Leave as it is unless the repository moves.', 'w3pie-roster-check' ) . '</p>';
		echo '</td></tr></table>';
		submit_button( __( 'Save settings', 'w3pie-roster-check' ) );
		echo '</form>';
	}
}
