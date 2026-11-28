<?php
/**
 * Getting ready for Ditty One.
 *
 * Ditty One is a rewrite that arrives as an update to this plugin. It converts
 * Dittys made with version 3, but not everything carries over, so this
 * tells site owners what to expect and holds the update back until they
 * allow it.
 *
 * This file is kept in the Ditty One repo (bin/templates/ditty-3-final/) so
 * the ditty-news-ticker repo stays clean for ordinary releases. For the last
 * Ditty 3 release before 4.0:
 *
 * 1. Copy it to ditty-news-ticker/includes/admin/v4.php.
 * 2. In includes/class-ditty.php, after the require of
 *    includes/class-ditty-render.php (outside the is_admin() block, because
 *    automatic updates run from cron), add:
 *    require_once DITTY_DIR . 'includes/admin/v4.php';
 * 3. Let Ditty One take over Dittys that have gone live, so Go live covers
 *    every placement while this plugin is still active:
 *    - At the top of ditty_render() in includes/helpers.php, after
 *      `global $ditty_singles;`, add:
 *        $pre = apply_filters( 'ditty_pre_render', null, $atts );
 *        if ( null !== $pre ) {
 *        	return $pre;
 *        }
 *    - In ditty_get_globals() in includes/helpers.php, change
 *      `return $prepared_ditty;` to:
 *        return apply_filters( 'ditty_globals', $prepared_ditty );
 * 4. Add an Upgrade Notice for 4.0.0 to readme.txt.
 * 5. Release it at least two WordPress.org update cycles before 4.0.0, so
 *    sites that update automatically get the hold first.
 * 6. Rebuild Ditty Classic from this release (node bin/build-classic.mjs
 *    --zip) and attach the zip to a GitHub release as ditty-classic.zip.
 *
 * WordPress.org may not accept a release that holds back its own update. If
 * it doesn't, remove ditty_v4_hold_update() and ditty_v4_no_auto_update()
 * and keep the notice.
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the site owner has allowed the update to version 4.
 *
 * @return bool
 */
function ditty_v4_allowed() {
	return (bool) get_option( 'ditty_allow_v4', false );
}

/**
 * Where to get Ditty Classic, the plugin that keeps this version running,
 * and the migration guide.
 *
 * @return array{classic:string,guide:string}
 */
function ditty_v4_links() {
	return wp_parse_args(
		(array) apply_filters( 'ditty_v4_links', array() ),
		array(
			'classic' => 'https://github.com/metaphorcreations/ditty-classic/releases/latest/download/ditty-classic.zip',
			'guide'   => 'https://dittyone.com/docs/moving-from-ditty-3/',
		)
	);
}

/**
 * Hide an update to version 4 or later until it has been allowed.
 *
 * @param object $transient The update_plugins transient.
 * @return object
 */
function ditty_v4_hold_update( $transient ) {
	$file = plugin_basename( DITTY_FILE );
	if ( ! is_object( $transient ) || empty( $transient->response[ $file ] ) ) {
		return $transient;
	}
	$update  = $transient->response[ $file ];
	$version = is_object( $update ) && isset( $update->new_version ) ? $update->new_version : '';
	if ( '' === $version || version_compare( $version, '4.0', '<' ) ) {
		return $transient;
	}

	$GLOBALS['ditty_v4_available'] = $version;
	if ( ditty_v4_allowed() ) {
		return $transient;
	}

	unset( $transient->response[ $file ] );
	if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
		$transient->no_update = array();
	}
	$transient->no_update[ $file ] = $update;
	return $transient;
}
add_filter( 'site_transient_update_plugins', 'ditty_v4_hold_update' );

/**
 * Never update to version 4 automatically unless it has been allowed.
 *
 * @param bool|null $update Whether to update.
 * @param object    $item   The update offer.
 * @return bool|null
 */
function ditty_v4_no_auto_update( $update, $item ) {
	if ( ! is_object( $item ) || empty( $item->plugin ) || plugin_basename( DITTY_FILE ) !== $item->plugin ) {
		return $update;
	}
	if ( isset( $item->new_version ) && version_compare( $item->new_version, '4.0', '>=' ) && ! ditty_v4_allowed() ) {
		return false;
	}
	return $update;
}
add_filter( 'auto_update_plugin', 'ditty_v4_no_auto_update', 10, 2 );

/**
 * What this site uses, sorted by what happens to it in version 4.
 *
 * @return array{carries:string[],changes:string[],lost:string[]} Sentences.
 */
function ditty_v4_compat_report() {
	global $wpdb;

	$report = array(
		'carries' => array(),
		'changes' => array(),
		'lost'    => array(),
	);

	$labels  = array(
		'default'         => __( 'Default', 'ditty-news-ticker' ),
		'wp_editor'       => __( 'WP Editor', 'ditty-news-ticker' ),
		'html'            => __( 'HTML', 'ditty-news-ticker' ),
		'posts_feed'      => __( 'Posts Feed', 'ditty-news-ticker' ),
		'post'            => __( 'Single Post', 'ditty-news-ticker' ),
		'rss_feed'        => __( 'RSS Feed', 'ditty-news-ticker' ),
		'xml'             => __( 'XML', 'ditty-news-ticker' ),
		'image'           => __( 'Image', 'ditty-news-ticker' ),
		'instagram_feed'  => __( 'Instagram Feed', 'ditty-news-ticker' ),
		'facebook_feed'   => __( 'Facebook Feed', 'ditty-news-ticker' ),
		'facebook_images' => __( 'Facebook Images', 'ditty-news-ticker' ),
		'facebook_post'   => __( 'Facebook Post', 'ditty-news-ticker' ),
		'threads_feed'    => __( 'Threads Feed', 'ditty-news-ticker' ),
		'google_sheets'   => __( 'Google Sheets', 'ditty-news-ticker' ),
	);
	$paid    = array( 'post' );
	$rebuild = array( 'google_sheets' );
	$dropped = array( 'facebook_post' );

	$table = $wpdb->prefix . 'ditty_items';
	$types = $wpdb->get_results( "SELECT item_type, COUNT(*) AS total FROM {$table} WHERE parent_id = 0 GROUP BY item_type", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	foreach ( (array) $types as $row ) {
		$type  = $row['item_type'];
		$label = isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
		/* translators: 1: item type, 2: number of items */
		$line = sprintf( __( '%1$s items (%2$d)', 'ditty-news-ticker' ), $label, (int) $row['total'] );
		if ( in_array( $type, $dropped, true ) || ! isset( $labels[ $type ] ) ) {
			$report['lost'][] = $line;
		} elseif ( in_array( $type, $rebuild, true ) ) {
			/* translators: %s: item type and count */
			$report['changes'][] = sprintf( __( '%s are not converted. Ditty One has a Google Sheets source, so rebuild these feeds with it after connecting your Google account.', 'ditty-news-ticker' ), $line );
		} elseif ( in_array( $type, $paid, true ) ) {
			/* translators: %s: item type and count */
			$report['changes'][] = sprintf( __( '%s need the paid Ditty One Pro plugin', 'ditty-news-ticker' ), $line );
		} else {
			$report['carries'][] = $line;
		}
	}

	$mixed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( SELECT ditty_id FROM {$table} WHERE parent_id = 0 GROUP BY ditty_id HAVING COUNT( DISTINCT CASE WHEN item_type IN ( 'default', 'wp_editor', 'html' ) THEN 'text' ELSE item_type END ) > 1 ) AS mixed" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( $mixed ) {
		/* translators: %d: number of Dittys */
		$report['changes'][] = sprintf( _n( '%d Ditty mixes several kinds of item. The free Ditty One plugin shows one kind per Ditty; the paid Ditty One Pro plugin shows them all.', '%d Dittys mix several kinds of item. The free Ditty One plugin shows one kind per Ditty; the paid Ditty One Pro plugin shows them all.', $mixed, 'ditty-news-ticker' ), $mixed );
	}

	$report['changes'][] = __( 'Layouts: your layout HTML and CSS are not carried over. Each Ditty gets the closest built-in card design, which you can change.', 'ditty-news-ticker' );
	$report['changes'][] = __( 'Displays: tickers stay tickers, lists become a one-column grid or a slider, and grids stay grids. Backgrounds, borders, padding and titles set on a display are not carried over.', 'ditty-news-ticker' );

	$timing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ditty_itemmeta WHERE meta_key = %s", 'timing' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( $timing ) {
		/* translators: %d: number of items */
		$report['lost'][] = sprintf( _n( 'Scheduling on %d item (Ditty Pro timing)', 'Scheduling on %d items (Ditty Pro timing)', $timing, 'ditty-news-ticker' ), $timing );
	}

	// Counted directly: the post type isn't registered unless the legacy code is loaded.
	$tickers = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ( 'auto-draft', 'trash' )", 'ditty_news_ticker' ) );
	if ( $tickers ) {
		/* translators: %d: number of News Tickers */
		$report['lost'][] = sprintf( _n( '%d News Ticker made with Ditty News Ticker 2 (the "Ditty News Ticker" legacy setting). These are not converted; Ditty Classic keeps them working.', '%d News Tickers made with Ditty News Ticker 2 (the "Ditty News Ticker" legacy setting). These are not converted; Ditty Classic keeps them working.', $tickers, 'ditty-news-ticker' ), $tickers );
	}

	return $report;
}

/**
 * The notice, on the Ditty, Plugins and Updates screens.
 */
function ditty_v4_notice() {
	$screen = get_current_screen();
	if ( ! $screen || ! current_user_can( 'update_plugins' ) ) {
		return;
	}
	$on_ditty = in_array( $screen->post_type, array( 'ditty', 'ditty_layout', 'ditty_display' ), true ) || false !== strpos( (string) $screen->id, 'ditty' );
	if ( ! $on_ditty && ! in_array( $screen->id, array( 'plugins', 'update-core' ), true ) ) {
		return;
	}

	// Run the hold filter so we know whether version 4 is out yet.
	get_site_transient( 'update_plugins' );
	$available = isset( $GLOBALS['ditty_v4_available'] ) ? $GLOBALS['ditty_v4_available'] : '';
	$allowed   = ditty_v4_allowed();
	$links     = ditty_v4_links();
	$report    = ditty_v4_compat_report();
	$name      = function ( $label, $url ) {
		return $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>' : '<strong>' . esc_html( $label ) . '</strong>';
	};
	?>
	<div class="notice notice-warning">
		<p><strong><?php esc_html_e( 'Ditty One is a new plugin, and it replaces this one as an update.', 'ditty-news-ticker' ); ?></strong></p>
		<p>
			<?php esc_html_e( 'Ditty One converts the Dittys on this site and keeps them where you placed them, but it works differently and not everything carries over. Facebook, Instagram, Images, Posts, RSS, Threads, XML and the Ditty Pro grid are built into Ditty One. Spreadsheets feeds need to be rebuilt with the Google Sheets source in Ditty One, and Ditty Pro item scheduling has no equivalent. Every Ditty 3 extension stops being used.', 'ditty-news-ticker' ); ?>
			<?php
			if ( $allowed ) {
				esc_html_e( 'You have allowed the update, so it installs like any other.', 'ditty-news-ticker' );
			} elseif ( $available ) {
				/* translators: %s: version number */
				echo esc_html( sprintf( __( 'Version %s is out. It is on hold for this site, and will not install automatically, until you allow it below.', 'ditty-news-ticker' ), $available ) );
			} else {
				esc_html_e( 'When it is released, it will be held back for this site, and will not install automatically, until you allow it below.', 'ditty-news-ticker' );
			}
			?>
		</p>
		<details>
			<summary><?php esc_html_e( 'What happens to this site\'s Dittys', 'ditty-news-ticker' ); ?></summary>
			<?php
			$sections = array(
				'carries' => __( 'Carries over', 'ditty-news-ticker' ),
				'changes' => __( 'Changes', 'ditty-news-ticker' ),
				'lost'    => __( 'Has no equivalent', 'ditty-news-ticker' ),
			);
			foreach ( $sections as $key => $heading ) {
				if ( ! $report[ $key ] ) {
					continue;
				}
				echo '<p><strong>' . esc_html( $heading ) . '</strong></p><ul style="list-style:disc;margin-left:1.5em">';
				foreach ( $report[ $key ] as $line ) {
					echo '<li>' . esc_html( $line ) . '</li>';
				}
				echo '</ul>';
			}
			?>
		</details>
		<p>
			<?php
			echo wp_kses_post(
				sprintf(
					/* translators: %s: Ditty Classic */
					__( 'Prefer to stay as you are? %s is this plugin, frozen: it keeps working with your Dittys, News Tickers and extensions, without updates or support. You can also run it beside Ditty One and move Dittys over one at a time.', 'ditty-news-ticker' ),
					$name( __( 'Ditty Classic', 'ditty-news-ticker' ), $links['classic'] )
				)
			);
			if ( $links['guide'] ) {
				echo ' <a href="' . esc_url( $links['guide'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Read the migration guide', 'ditty-news-ticker' ) . '</a>';
			}
			?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ditty_v4_allow' ); ?>
			<input type="hidden" name="action" value="ditty_v4_allow" />
			<input type="hidden" name="allow" value="<?php echo $allowed ? '0' : '1'; ?>" />
			<p>
				<button class="button">
					<?php echo esc_html( $allowed ? __( 'Hold the Ditty One update again', 'ditty-news-ticker' ) : __( 'I\'ve read this. Allow the update to Ditty One', 'ditty-news-ticker' ) ); ?>
				</button>
			</p>
		</form>
	</div>
	<?php
}
add_action( 'admin_notices', 'ditty_v4_notice' );

/**
 * Save the site owner's choice.
 */
function ditty_v4_save_choice() {
	if ( ! current_user_can( 'update_plugins' ) ) {
		wp_die( esc_html__( 'You are not allowed to do that.', 'ditty-news-ticker' ) );
	}
	check_admin_referer( 'ditty_v4_allow' );
	if ( ! empty( $_POST['allow'] ) ) {
		update_option( 'ditty_allow_v4', 1 );
	} else {
		delete_option( 'ditty_allow_v4' );
	}
	wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
	exit;
}
add_action( 'admin_post_ditty_v4_allow', 'ditty_v4_save_choice' );
