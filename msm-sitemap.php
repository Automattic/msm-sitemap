<?php
/**
 * MSM Sitemap - joint collaboration between Metro.co.uk, MAKE, Alley Interactive, and WordPress VIP.
 *
 * @package           automattic/msm-sitemap
 * @author            Automattic
 * @copyright         2015-onwards Artur Synowiec, Paul Kevan, and contributors.
 * @license           GPL-2.0-or-later
 *
 * @wordpress-plugin
 * Plugin Name:       MSM Sitemap
 * Plugin URI:        https://github.com/Automattic/msm-sitemap
 * Description:       Comprehensive sitemaps for your WordPress site.
 * Version:           1.6.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Metro.co.uk, MAKE, Alley Interactive, WordPress VIP.
 * Text Domain:       msm-sitemap
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.txt
 */

use Automattic\MSM_Sitemap\Site;
use Automattic\MSM_Sitemap\Admin\UI;
use Automattic\MSM_Sitemap\Infrastructure\Factories\UrlEntryFactory;
use Automattic\MSM_Sitemap\Domain\ValueObjects\UrlSet;

// Include the Site class early to ensure it's available
require __DIR__ . '/includes/Site.php';
require __DIR__ . '/includes/Admin/ActionHandlers.php';
require __DIR__ . '/includes/Admin/Notifications.php';
require __DIR__ . '/includes/Admin/UI.php';
require __DIR__ . '/includes/StylesheetManager.php';
require __DIR__ . '/includes/Permalinks.php';
require __DIR__ . '/includes/CronService.php';
require __DIR__ . '/includes/msm-sitemap-builder-cron.php';
require __DIR__ . '/includes/Domain/ValueObjects/UrlEntry.php';
require __DIR__ . '/includes/Domain/ValueObjects/UrlSet.php';
require __DIR__ . '/includes/Domain/ValueObjects/SitemapIndexEntry.php';
require __DIR__ . '/includes/Domain/ValueObjects/SitemapIndexCollection.php';
require __DIR__ . '/includes/Infrastructure/Factories/UrlEntryFactory.php';
require __DIR__ . '/includes/Infrastructure/Factories/UrlSetFactory.php';
require __DIR__ . '/includes/Infrastructure/Factories/SitemapIndexEntryFactory.php';
require __DIR__ . '/includes/Infrastructure/Factories/SitemapIndexCollectionFactory.php';

if ( defined( 'WP_CLI' ) && true === WP_CLI ) {
	require __DIR__ . '/includes/wp-cli.php';
	WP_CLI::add_command( 'msm-sitemap', 'Metro_Sitemap_CLI' );
}

class Metro_Sitemap {

	const DEFAULT_POSTS_PER_SITEMAP_PAGE = 500;

	const SITEMAP_CPT = 'msm_sitemap';

	/**
	 * Most modified posts the cron picks up in one run.
	 */
	const MODIFIED_POSTS_PER_RUN = 1000;

	/**
	 * Days of indexed URL counts shown in the admin stats graph.
	 */
	const STATS_NUM_DAYS = 10;

	public static $index_by_year = false;

	/**
	 * Register actions for our hook
	 */
	public static function setup() {
		define( 'MSM_INTERVAL_PER_GENERATION_EVENT', 60 ); // how far apart should full cron generation events be spaced

		add_filter( 'cron_schedules', array( __CLASS__, 'sitemap_15_min_cron_interval' ) );

		// Filter to allow the sitemap to be indexed by year
		self::$index_by_year = apply_filters( 'msm_sitemap_index_by_year', false );

		// A cron schedule for creating/updating sitemap posts based on updated content since the last run
		add_action( 'init', array( __CLASS__, 'sitemap_init' ) );
		add_action( 'admin_init', array( __CLASS__, 'sitemap_init_cron' ) );
		add_action( 'redirect_canonical', array( __CLASS__, 'disable_canonical_redirects_for_sitemap_xml' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'create_post_type' ) );
		add_filter( 'posts_pre_query', array( __CLASS__, 'disable_main_query_for_sitemap_xml' ), 10, 2 );
		add_filter( 'template_include', array( __CLASS__, 'load_sitemap_template' ) );

		// Hook into post deletion/trashing to trigger sitemap updates
		add_action( 'deleted_post', array( __CLASS__, 'handle_post_deletion' ), 10, 2 );
		add_action( 'trashed_post', array( __CLASS__, 'handle_post_deletion' ), 10, 1 );

		// Hook into status and date changes, which the modified posts cron does not catch
		add_action( 'transition_post_status', array( __CLASS__, 'handle_post_status_transition' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'handle_post_date_change' ), 10, 3 );

		// By default, we use wp-cron to help generate the full sitemap.
		// However, this will let us override it, if necessary, like on WP.com
		if ( true === apply_filters( 'msm_sitemap_use_cron_builder', true ) ) {
			MSM_Sitemap_Builder_Cron::setup();
		}

		\Automattic\MSM_Sitemap\Permalinks::setup();
		\Automattic\MSM_Sitemap\StylesheetManager::setup();

		// Disable WordPress core sitemaps to prevent conflicts
		add_filter( 'wp_sitemaps_enabled', '__return_false' );
	}

	/**
	 * Register 15 minute cron interval for latest articles
	 *
	 * @param array[] $schedules
	 * @return array[] modified schedules
	 */
	public static function sitemap_15_min_cron_interval( $schedules ) {
		$schedules['ms-sitemap-15-min-cron-interval'] = array(
			'interval' => 900,
			'display'  => __( 'Every 15 minutes', 'msm-sitemap' ),
		);
		return $schedules;
	}

	/**
	 * Register endpoint for sitemap and other hooks
	 */
	public static function sitemap_init() {
		if ( ! defined( 'WPCOM_SKIP_DEFAULT_SITEMAP' ) ) {
			define( 'WPCOM_SKIP_DEFAULT_SITEMAP', true );
		}

		self::sitemap_rewrite_init();

		add_filter( 'robots_txt', array( __CLASS__, 'robots_txt' ), 10, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'metro_sitemap_menu' ) );
		add_action( 'msm_cron_update_sitemap', array( __CLASS__, 'update_sitemap_from_modified_posts' ) );
		add_action( 'wp_ajax_msm-sitemap-get-sitemap-counts', array( __CLASS__, 'ajax_get_sitemap_counts' ) );
	}

	/**
	 * Setup rewrite rules for the sitemap
	 */
	public static function sitemap_rewrite_init() {
		// Allow 'sitemap=true' parameter
		add_rewrite_tag( '%sitemap%', 'true' );

		// Define rewrite rules for the index based on the setup
		if ( self::$index_by_year ) {
			add_rewrite_tag( '%sitemap-year%', '[0-9]{4}' );
			add_rewrite_rule( '^sitemap-([0-9]{4}).xml$', 'index.php?sitemap=true&sitemap-year=$matches[1]', 'top' );
		} else {
			add_rewrite_rule( '^sitemap.xml$', 'index.php?sitemap=true', 'top' );
		}
	}

	/**
	 * Register admin menu for sitemap
	 */
	public static function metro_sitemap_menu() {
		$page_hook = add_management_page( __( 'Sitemap', 'msm-sitemap' ), __( 'Sitemap', 'msm-sitemap' ), 'manage_options', 'metro-sitemap', array( UI::class, 'render_options_page' ) );
		add_action( 'admin_print_scripts-' . $page_hook, array( __CLASS__, 'add_admin_scripts' ) );
	}

	public static function add_admin_scripts() {
		wp_enqueue_script( 'flot', plugins_url( '/js/flot/jquery.flot.js', __FILE__ ), array( 'jquery' ) );
		wp_enqueue_script( 'msm-sitemap-admin', plugins_url( '/js/msm-sitemap-admin.js', __FILE__ ), array( 'jquery', 'flot' ) );
		wp_enqueue_script( 'flot-time', plugins_url( '/js/flot/jquery.flot.time.js', __FILE__ ), array( 'jquery', 'flot' ) );

		wp_enqueue_style( 'msm-sitemap-css', plugins_url( 'css/style.css', __FILE__ ) );
		wp_enqueue_style( 'noticons', '//s0.wordpress.com/i/noticons/noticons.css' );
	}

	/**
	 * Retrieve sitemap counts and stats for AJAX/REST endpoints.
	 *
	 * @param int $num_days Number of days of stats to retrieve.
	 * @return array
	 */
	public static function get_sitemap_counts_data( $num_days = self::STATS_NUM_DAYS ) {
		return array(
			'total_indexed_urls'   => number_format_i18n( self::get_total_indexed_url_count() ),
			'total_sitemaps'       => number_format_i18n( self::count_sitemaps() ),
			'sitemap_indexed_urls' => self::get_recent_sitemap_url_counts( $num_days ),
		);
	}

	public static function ajax_get_sitemap_counts() {
		check_admin_referer( 'msm-sitemap-action' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( __( 'You do not have sufficient permissions to access this page.', 'msm-sitemap' ) );
		}

		$n = self::STATS_NUM_DAYS;
		if ( isset( $_REQUEST['num_days'] ) ) {
			$n = intval( $_REQUEST['num_days'] );
		}

		$data = self::get_sitemap_counts_data( $n );

		wp_send_json( $data );
	}

	/**
	 * Displays a notice, error or warning to the user
	 *
	 * @param str $message The message to show to the user
	 */
	public static function show_action_message( $message, $level = 'notice' ) {
		$class = 'updated';
		if ( $level === 'warning' ) {
			$class = 'update-nag';
		} elseif ( $level === 'error' ) {
			$class = 'error';
		}

		echo '<div class="' . esc_attr( $class ) . ' msm-sitemap-message"><p>' . wp_kses( $message, wp_kses_allowed_html( 'post' ) ) . '</p></div>';
	}

	/**
	 * Counts the number of sitemaps that have been generated.
	 *
	 * @return int The number of sitemaps that have been generated
	 */
	public static function count_sitemaps() {
		$count = wp_count_posts( self::SITEMAP_CPT );
		return (int) $count->publish;
	}

	/**
	 * Gets the current number of URLs indexed by msm-sitemap accross all sitemaps.
	 *
	 * @return int The number of total number URLs indexed
	 */
	public static function get_total_indexed_url_count() {
		return intval( get_option( 'msm_sitemap_indexed_url_count', 0 ) );
	}

	/**
	 * Returns the $n most recent sitemap indexed url counts.
	 *
	 * @param int $n The number of days of sitemap stats to grab.
	 * @return array An array of sitemap stats
	 */
	public static function get_recent_sitemap_url_counts( $n = 7 ) {
		$stats = array();

		for ( $i = 0; $i < $n; $i++ ) {
			$date = wp_date( 'Y-m-d' );
			$date = date( 'Y-m-d', strtotime( "-$i days", strtotime( $date ) ) );

			list( $year, $month, $day ) = explode( '-', $date );

			$stats[ $date ] = self::get_indexed_url_count( $year, $month, $day );
		}

		return $stats;
	}

	/**
	 * Gets the number of URLs indexed for the given sitemap.
	 *
	 * @param array $sitemaps The sitemaps to retrieve counts for.
	 */
	public static function get_indexed_url_count( $year, $month, $day ) {
		$sitemap_id = self::get_sitemap_post_id( $year, $month, $day );

		if ( $sitemap_id ) {
			return intval( get_post_meta( $sitemap_id, 'msm_indexed_url_count', true ) );
		}

		return false;
	}

	/**
	 * Add entries to the bottom of robots.txt
	 */
	public static function robots_txt( $output, $public ) {

		// Make sure the site isn't private
		if ( '1' == $public ) {
			$output .= '# Sitemap archive' . PHP_EOL;

			if ( Site::is_indexed_by_year() ) {
				$years = self::check_year_has_posts();
				foreach ( $years as $year ) {
					$output .= 'Sitemap: ' . Site::get_sitemap_index_url( (int) $year ) . PHP_EOL;
				}

				$output .= PHP_EOL;
			} else {
				$output .= 'Sitemap: ' . Site::get_sitemap_index_url() . PHP_EOL . PHP_EOL;
			}
		}
		return $output;
	}

	/**
	 * Add cron jobs required to generate these sitemaps
	 *
	 * Note: Cron is NOT auto-enabled on fresh installs to prevent resource issues
	 * on large sites. Users must explicitly enable via CLI or admin interface.
	 */
	public static function sitemap_init_cron() {
		// Cron is NOT auto-enabled - users must explicitly enable it
		// This prevents resource issues on sites with millions of articles
		// Use the service to check if auto-enable should happen
		if ( \Automattic\MSM_Sitemap\Cron_Service::should_auto_enable_cron() ) {
			\Automattic\MSM_Sitemap\Cron_Service::enable_cron();
		}
	}

	/**
	 * Disable canonical redirects for the sitemap files
	 *
	 * @see http://codex.wordpress.org/Function_Reference/redirect_canonical
	 * @param string $redirect_url
	 * @param string $requested_url
	 * @return string URL to redirect
	 */
	public static function disable_canonical_redirects_for_sitemap_xml( $redirect_url, $requested_url ) {
		if ( Site::is_indexed_by_year() ) {
			$pattern = '|sitemap-([0-9]{4})\.xml|';
		} else {
			$pattern = '|sitemap\.xml|';
		}

		if ( preg_match( $pattern, $requested_url ) ) {
			return $requested_url;
		}
		return $redirect_url;
	}

	/**
	 * Hook allows developers to extend the sitemap functionality easily and integrate their custom post statuses.
	 *
	 * Rather than having to modify the plugin code, developers can use this filter to add their custom post statuses.
	 *
	 * @since 1.5.0
	 */
	public static function get_post_status(): string {
		$default_status = 'publish';
		$post_status    = apply_filters( 'msm_sitemap_post_status', $default_status );

		$allowed_statuses = get_post_stati();

		if ( ! in_array( $post_status, $allowed_statuses ) ) {
			$post_status = $default_status;
		}

		return $post_status;
	}

	/**
	 * Return range of years for posts in the database
	 *
	 * @return int[] valid years
	 */
	public static function get_post_year_range() {
		/**
		 * Allow the post year range to be short-circuited.
		 *
		 * @param array|false $pre The pre-filtered value. If false, the default value will be used.
		 */
		$pre = apply_filters( 'msm_sitemap_pre_get_post_year_range', false );

		// Return the pre-filtered value if it's an array.
		if ( is_array( $pre ) ) {
			return $pre;
		}

		$oldest_post_date_year = wp_cache_get( 'oldest_post_date_year', 'msm_sitemap' );

		if ( false === $oldest_post_date_year ) {
			global $wpdb;

			$post_types_in = self::get_supported_post_types_in();

			$oldest_post_date_year = $wpdb->get_var( $wpdb->prepare( "SELECT DISTINCT YEAR(post_date) as year FROM $wpdb->posts WHERE post_status = %s AND post_type IN ( {$post_types_in} ) AND post_date > 0 ORDER BY year ASC LIMIT 1", self::get_post_status() ) );

			wp_cache_set( 'oldest_post_date_year', $oldest_post_date_year, 'msm_sitemap', WEEK_IN_SECONDS );
		}

		if ( null !== $oldest_post_date_year ) {
			$current_year = wp_date( 'Y' );
			return range( (int) $oldest_post_date_year, $current_year );
		}

		return array();
	}

	/**
	 * Get every year that has valid posts in a range
	 *
	 * @return int[] years with posts
	 */
	public static function check_year_has_posts() {
		$all_years = self::get_post_year_range();

		$years_with_posts = array();
		foreach ( $all_years as $year ) {
			if ( self::date_range_has_posts( self::get_date_stamp( $year, 1, 1 ), self::get_date_stamp( $year, 12, 31 ) ) ) {
				$years_with_posts[] = $year;
			}
		}
		return $years_with_posts;
	}

	/**
	 * Get properly formatted data stamp from year, month, and day
	 *
	 * @param int $year
	 * @param int $month
	 * @param int $day
	 * @return string formatted stamp
	 */
	public static function get_date_stamp( $year, $month, $day ) {
		return sprintf( '%s-%s-%s', $year, str_pad( $month, 2, '0', STR_PAD_LEFT ), str_pad( $day, 2, '0', STR_PAD_LEFT ) );
	}

	/**
	 * Does a current date range have posts?
	 *
	 * @param string $start_date
	 * @param string $end_date
	 * @return int|false
	 */
	public static function date_range_has_posts( $start_date, $end_date ) {
		global $wpdb;

		// Validate date format and existence
		if (
			! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_date ) ||
			! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date )
		) {
			return null;
		}
		list( $start_year, $start_month, $start_day ) = explode( '-', $start_date );
		list( $end_year, $end_month, $end_day )       = explode( '-', $end_date );
		if (
			! checkdate( (int) $start_month, (int) $start_day, (int) $start_year ) ||
			! checkdate( (int) $end_month, (int) $end_day, (int) $end_year )
		) {
			return null;
		}

		$start_date .= ' 00:00:00';
		$end_date   .= ' 23:59:59';
		$post_status = self::get_post_status();

		$post_types_in = self::get_supported_post_types_in();
		return $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_status = %s AND post_date >= %s AND post_date <= %s AND post_type IN ( {$post_types_in} ) LIMIT 1", $post_status, $start_date, $end_date ) );
	}

	/**
	 * Get a list of support post_type IDs for a given date
	 *
	 * @param string $sitemap_date Date in Y-m-d
	 * @param int    $limit        Number of post IDs to return
	 * @return array IDs of posts
	 */
	public static function get_post_ids_for_date( $sitemap_date, int $limit = 500 ) {
		global $wpdb;

		if ( $limit < 1 ) {
			return array();
		}

		// Validate date format and existence
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $sitemap_date ) ) {
			return array();
		}
		list( $year, $month, $day ) = explode( '-', $sitemap_date );
		if ( ! checkdate( (int) $month, (int) $day, (int) $year ) ) {
			return array();
		}

		$post_status   = self::get_post_status();
		$start_date    = $sitemap_date . ' 00:00:00';
		$end_date      = $sitemap_date . ' 23:59:59';
		$post_types_in = self::get_supported_post_types_in();

		$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_date FROM $wpdb->posts WHERE post_status = %s AND post_date >= %s AND post_date <= %s AND post_type IN ( {$post_types_in} ) LIMIT %d", $post_status, $start_date, $end_date, $limit ) );

		usort( $posts, array( __CLASS__, 'order_by_post_date' ) );

		$post_ids = wp_list_pluck( $posts, 'ID' );

		return array_map( 'intval', $post_ids );
	}

	/**
	 * Generate sitemap for a date; this is where XML is rendered.
	 *
	 * @param string $sitemap_date
	 */
	public static function generate_sitemap_for_date( $sitemap_date ) {
		global $wpdb;

		list( $year, $month, $day ) = explode( '-', $sitemap_date );

		$sitemap_name   = $sitemap_date;
		$sitemap_exists = false;

		$sitemap_data = array(
			'post_name'   => $sitemap_name,
			'post_title'  => $sitemap_name,
			'post_type'   => self::SITEMAP_CPT,
			// Sitemap posts are always published, whatever status the sitemap's posts have,
			// as the index and daily sitemap lookups only find published sitemap posts.
			'post_status' => 'publish',
			'post_date'   => $sitemap_date,
		);

		$sitemap_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type = %s AND post_name = %s LIMIT 1", self::SITEMAP_CPT, $sitemap_name ) );

		$per_page = apply_filters( 'msm_sitemap_entry_posts_per_page', self::DEFAULT_POSTS_PER_SITEMAP_PAGE );
		$post_ids = self::get_post_ids_for_date( $sitemap_date, $per_page );

		if ( empty( $post_ids ) ) {
			// If no entries - delete the whole sitemap post
			if ( $sitemap_id ) {
				self::delete_sitemap_by_id( $sitemap_id );
			}
			return;
		}

		if ( $sitemap_id ) {
			$sitemap_exists = true;
		} else {
			$sitemap_id     = wp_insert_post( $sitemap_data );
			$sitemap_exists = true;
		}

		// Load the posts and their terms (for permalinks) in one go, rather than per post in the loop.
		_prime_post_caches( $post_ids, true, false );

		$total_url_count = self::get_total_indexed_url_count();

		// For migration: in case the previous version used an array for this option
		if ( is_array( $total_url_count ) ) {
			$total_url_count = array_sum( $total_url_count );
			update_option( 'msm_sitemap_indexed_url_count', $total_url_count, false );
		}

		// Get XSL stylesheet reference
		$stylesheet = \Automattic\MSM_Sitemap\StylesheetManager::get_sitemap_stylesheet_reference();
		// $stylesheet = '';
		// SimpleXML doesn't allow us to define namespaces using addAttribute, so we need to specify them in the construction instead.
		$namespaces = apply_filters(
			'msm_sitemap_namespace',
			array(
				'xmlns:xsi'          => 'http://www.w3.org/2001/XMLSchema-instance',
				'xmlns'              => 'http://www.sitemaps.org/schemas/sitemap/0.9',
				'xmlns:n'            => 'http://www.google.com/schemas/sitemap-news/0.9',
				'xmlns:image'        => 'http://www.google.com/schemas/sitemap-image/1.1',
				'xsi:schemaLocation' => 'http://www.sitemaps.org/schemas/sitemap/0.9 http://www.sitemaps.org/schemas/sitemap/0.9/sitemap.xsd',
			)
		);

		$namespace_str = '<?xml version="1.0" encoding="utf-8"?>' . $stylesheet . '<urlset';
		foreach ( $namespaces as $ns => $value ) {
			$namespace_str .= sprintf( ' %s="%s"', esc_attr( $ns ), esc_attr( $value ) );
		}
		$namespace_str .= '></urlset>';

		// Create XML
		$xml = new SimpleXMLElement( $namespace_str );

		$url_count     = 0;
		$original_post = $GLOBALS['post'] ?? null;

		// Add URL entries to XML
		foreach ( $post_ids as $post_id ) {
			// Set up the global post, so msm_sitemap_skip_post and msm_sitemap_entry
			// callbacks can use get_post(), get_the_ID() and other template tags.
			$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			setup_postdata( $GLOBALS['post'] );

			$url_entry = \Automattic\MSM_Sitemap\Infrastructure\Factories\UrlEntryFactory::from_post( (int) $post_id );
			if ( ! $url_entry ) {
				continue;
			}

			$url = $xml->addChild( 'url' );
			$url->addChild( 'loc', esc_url( $url_entry->loc() ) );

			if ( $url_entry->lastmod() ) {
				$url->addChild( 'lastmod', $url_entry->lastmod() );
			}

			if ( $url_entry->changefreq() ) {
				$url->addChild( 'changefreq', $url_entry->changefreq() );
			}

			if ( $url_entry->priority() ) {
				$url->addChild( 'priority', (string) $url_entry->priority() );
			}

			apply_filters( 'msm_sitemap_entry', $url );

			++$url_count;
			// TODO: add images to sitemap via <image:image> tag
		}

		$GLOBALS['post'] = $original_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( $original_post instanceof WP_Post ) {
			setup_postdata( $original_post );
		}

		// If all posts were skipped, remove the sitemap post.
		if ( 0 === $url_count ) {
			self::delete_sitemap_by_id( $sitemap_id );
			wp_reset_postdata();
			return;
		}

		$generated_xml_string = $xml->asXML();

		// Save the sitemap
		if ( $sitemap_exists ) {
			// Get the previous post count
			$previous_url_count = intval( get_post_meta( $sitemap_id, 'msm_indexed_url_count', true ) );

			// Update the total post count with the difference
			$total_url_count += $url_count - $previous_url_count;

			// Touch the post to update post_modified timestamp.
			// This ensures the sitemap index shows when sitemaps were last regenerated.
			// Also publish sitemap posts saved with a custom status by earlier versions.
			wp_update_post(
				array(
					'ID'          => $sitemap_id,
					'post_status' => 'publish',
				)
			);

			update_post_meta( $sitemap_id, 'msm_sitemap_xml', $generated_xml_string );
			update_post_meta( $sitemap_id, 'msm_indexed_url_count', $url_count );
			do_action( 'msm_update_sitemap_post', $sitemap_id, $year, $month, $day, $generated_xml_string, $url_count );
		} else {
			/* Should no longer hit this */
			$sitemap_id = wp_insert_post( $sitemap_data );
			add_post_meta( $sitemap_id, 'msm_sitemap_xml', $generated_xml_string );
			add_post_meta( $sitemap_id, 'msm_indexed_url_count', $url_count );
			do_action( 'msm_insert_sitemap_post', $sitemap_id, $year, $month, $day, $generated_xml_string, $url_count );

			// Update the total url count
			$total_url_count += $url_count;
		}

		// Update indexed url counts
		update_option( 'msm_sitemap_indexed_url_count', $total_url_count, false );

		wp_reset_postdata();
	}

	public static function delete_sitemap_for_date( $sitemap_date ) {
		list( $year, $month, $day ) = explode( '-', $sitemap_date );
		$sitemap_id                 = self::get_sitemap_post_id( $year, $month, $day );
		if ( ! $sitemap_id ) {
			return false;
		}
		return self::delete_sitemap_by_id( $sitemap_id );
	}

	public static function delete_sitemap_by_id( $sitemap_id ) {
		$sitemap = get_post( $sitemap_id );
		if ( ! $sitemap ) {
			return false;
		}

		$sitemap_date               = date( 'Y-m-d', strtotime( $sitemap->post_date ) );
		list( $year, $month, $day ) = explode( '-', $sitemap_date );

		$total_url_count  = self::get_total_indexed_url_count();
		$total_url_count -= intval( get_post_meta( $sitemap_id, 'msm_indexed_url_count', true ) );
		update_option( 'msm_sitemap_indexed_url_count', $total_url_count, false );

		wp_delete_post( $sitemap_id, true );
		do_action( 'msm_delete_sitemap_post', $sitemap_id, $year, $month, $day );
	}

	/**
	 * Clear the stored rewrite rules on activation and deactivation.
	 *
	 * WordPress rebuilds them on the next request, with or without the
	 * sitemap rules, so /sitemap.xml works straight away.
	 *
	 * @since 1.6.0
	 */
	public static function clear_rewrite_rules(): void {
		delete_option( 'rewrite_rules' );
	}

	/**
	 * Register our CPT and its meta.
	 *
	 * Sitemap posts and their XML are written only by the plugin (cron and
	 * WP-CLI, through wp_insert_post() and update_post_meta(), which do not
	 * check capabilities). The stored XML is served as the site's sitemap, so
	 * no user may create or edit these posts or their meta: the post type
	 * gets its own capabilities that no role is granted, and the meta denies
	 * every write.
	 */
	public static function create_post_type() {
		register_post_type(
			self::SITEMAP_CPT,
			array(
				'labels'          => array(
					'name'          => __( 'Sitemaps', 'msm-sitemap' ),
					'singular_name' => __( 'Sitemap', 'msm-sitemap' ),
				),
				'public'          => false,
				'has_archive'     => false,
				'rewrite'         => false,
				'show_ui'         => false,
				'capability_type' => self::SITEMAP_CPT,
				'map_meta_cap'    => true,
				'supports'        => array(
					'title',
				),
			)
		);

		$meta_types = array(
			'msm_sitemap_xml'       => 'string',
			'msm_indexed_url_count' => 'integer',
		);
		foreach ( $meta_types as $meta_key => $type ) {
			register_post_meta(
				self::SITEMAP_CPT,
				$meta_key,
				array(
					'type'          => $type,
					'single'        => true,
					'auth_callback' => '__return_false',
				)
			);
		}
	}

	/**
	 * Get posts modified within the last hour
	 *
	 * @return object[] modified posts
	 */
	public static function get_last_modified_posts() {
		global $wpdb;

		$sitemap_last_run = get_option( 'msm_sitemap_update_last_run', false );

		// Use the last run time if set, otherwise current time minus 1 hour for posts changed within the last hour.
		$date = gmdate( 'Y-m-d H:i:s', $sitemap_last_run ?: time() - 3600 );

		$post_types_in = self::get_supported_post_types_in();

		// Oldest first, so a run that hits the limit can record where it got up to (see get_next_last_run()).
		$query = $wpdb->prepare( "SELECT ID, post_date, post_modified_gmt FROM $wpdb->posts WHERE post_type IN ( {$post_types_in} ) AND post_status = %s AND post_modified_gmt >= %s ORDER BY post_modified_gmt ASC LIMIT %d", self::get_post_status(), $date, self::MODIFIED_POSTS_PER_RUN );

		/**
		 * Filter the query used to get the last modified posts.
		 * $wpdb->prepare() should be used for security if a new replacement query is created in the callback.
		 *
		 * To let the cron carry on from where a run with 1,000 results stopped, select post_modified_gmt
		 * and order by it, oldest first. Without it, changes beyond the first 1,000 are skipped.
		 *
		 * @param string $query         The query to use to get the last modified posts.
		 * @param string $post_types_in A comma-separated list of post types to include in the query.
		 * @param string $date          The cutoff date in MySQL DATETIME format (UTC), for comparison against post_modified_gmt.
		 */
		$query = apply_filters( 'msm_pre_get_last_modified_posts', $query, $post_types_in, $date );

		// An empty query, such as a filter switching this pass off, makes get_results() return null.
		return $wpdb->get_results( $query ) ?: array();
	}

	/**
	 * Get dates for an array of posts
	 *
	 * @param object[] $posts
	 * @return string[] unique dates of each post.
	 */
	public static function get_post_dates( $posts ) {
		$dates = array();
		foreach ( $posts as $post ) {
			$dates[] = date( 'Y-m-d', strtotime( $post->post_date ) );
		}
		$dates = array_unique( $dates );

		return $dates;
	}

	/**
	 * Update the sitemap with changes from recently modified posts
	 */
	public static function update_sitemap_from_modified_posts() {
		// Check if cron is enabled before processing
		if ( ! \Automattic\MSM_Sitemap\Cron_Service::is_cron_enabled() ) {
			return;
		}

		$time                = time();
		$run_started         = $time;
		$today               = wp_date( 'Y-m-d' );
		$last_modified_posts = self::get_last_modified_posts();
		$dates               = self::get_post_dates( $last_modified_posts );

		foreach ( $dates as $date ) {
			list( $year, $month, $day ) = explode( '-', $date );

			// Do not queue dates that don't exist or are in the future. Post dates are in the site's timezone, so compare with today there.
			if ( false === checkdate( $month, $day, $year ) || $date > $today ) {
				continue;
			}

			$time += MSM_INTERVAL_PER_GENERATION_EVENT;

			do_action( 'msm_update_sitemap_for_year_month_date', array( $year, $month, $day ), $time );
		}
		update_option( 'msm_sitemap_update_last_run', self::get_next_last_run( $last_modified_posts, $run_started ), false );
	}

	/**
	 * Work out the last run time to record, so the next run starts where this one stopped.
	 *
	 * @param object[] $posts       The modified posts this run picked up.
	 * @param int      $run_started When this run started.
	 * @return int Timestamp.
	 */
	private static function get_next_last_run( array $posts, int $run_started ): int {
		if ( count( $posts ) < self::MODIFIED_POSTS_PER_RUN ) {
			return $run_started;
		}

		// Hit the limit, so carry on from the newest change picked up.
		$latest = 0;
		foreach ( $posts as $post ) {
			if ( isset( $post->post_modified_gmt ) ) {
				$latest = max( $latest, (int) strtotime( $post->post_modified_gmt . ' UTC' ) );
			}
		}

		// A filtered query without post_modified_gmt can't be resumed.
		if ( ! $latest ) {
			return $run_started;
		}

		// A full batch modified in a single second would otherwise be picked up again forever.
		$previous = (int) get_option( 'msm_sitemap_update_last_run' );

		return max( $latest, $previous + 1 );
	}

	/**
	 * Trigger rendering of the actual sitemap
	 */
	public static function load_sitemap_template( $template ) {
		if ( get_query_var( 'sitemap' ) === 'true' ) {
			$template = __DIR__ . '/templates/full-sitemaps.php';
		}
		return $template;
	}

	/**
	 * Disable Main Query when rendering sitemaps
	 *
	 * @param array|null $posts array of post data or null
	 * @param WP_Query   $query The WP_Query instance.
	 */
	public static function disable_main_query_for_sitemap_xml( $posts, $query ) {
		if ( $query->is_main_query() && isset( $query->query_vars['sitemap'] ) && 'true' === $query->query_vars['sitemap'] ) {
			$posts = array();
		}
		return $posts;
	}

	/**
	 * Build Root sitemap XML
	 * Can be all days (default) or a specific year.
	 *
	 * @param int|boolean $year
	 */
	public static function build_root_sitemap_xml( $year = false ) {
		$xml_prefix = '<?xml version="1.0" encoding="utf-8"?>';
		$stylesheet = \Automattic\MSM_Sitemap\StylesheetManager::get_index_stylesheet_reference();
		global $wpdb;

		// Direct query because we just want dates of the sitemap entries and this is much faster than WP_Query
		// We need both post_date (for URL) and post_modified (for lastmod per Google's sitemap spec)
		if ( is_numeric( $year ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$results = $wpdb->get_results( $wpdb->prepare( "SELECT post_date, post_modified FROM $wpdb->posts WHERE post_type = %s AND YEAR(post_date) = %s AND post_status = 'publish' ORDER BY post_date DESC LIMIT 10000", self::SITEMAP_CPT, $year ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$results = $wpdb->get_results( $wpdb->prepare( "SELECT post_date, post_modified FROM $wpdb->posts WHERE post_type = %s AND post_status = 'publish' ORDER BY post_date DESC LIMIT 10000", self::SITEMAP_CPT ) );
		}

		// Build mapping of date -> modified time, and extract unique dates for BC filter
		$date_to_modified = array();
		$sitemaps         = array();
		foreach ( $results as $row ) {
			if ( ! isset( $date_to_modified[ $row->post_date ] ) ) {
				$date_to_modified[ $row->post_date ] = $row->post_modified;
				$sitemaps[]                          = $row->post_date;
			}
		}

		/**
		 * Filter daily sitemaps from the index by date.
		 *
		 * Expects an array of dates in MySQL DATETIME format [ Y-m-d H:i:s ].
		 *
		 * Since adding dates that do not have posts is pointless, this filter is primarily intended for removing
		 * dates before or after a specific date or possibly targeting specific dates to exclude.
		 *
		 * @since 1.4.0
		 *
		 * @param array  $sitemaps Array of dates in MySQL DATETIME format [ Y-m-d H:i:s ].
		 * @param string $year     Year that sitemap is being generated for.
		 */
		$sitemaps = apply_filters( 'msm_sitemap_index', $sitemaps, $year );

		// Group the daily sitemaps into one entry per month, using the newest modified time of each month
		if ( Site::is_indexed_by_month() ) {
			$month_to_modified = array();
			foreach ( $sitemaps as $sitemap_date ) {
				$month_date = substr( $sitemap_date, 0, 7 ) . '-01 00:00:00';
				$modified   = $date_to_modified[ $sitemap_date ] ?? $sitemap_date;
				if ( ! isset( $month_to_modified[ $month_date ] ) || $modified > $month_to_modified[ $month_date ] ) {
					$month_to_modified[ $month_date ] = $modified;
				}
			}
			$sitemaps         = array_keys( $month_to_modified );
			$date_to_modified = $month_to_modified;
		}

		// Create sitemap index entries using our domain objects, passing the modification times
		$entries = \Automattic\MSM_Sitemap\Infrastructure\Factories\SitemapIndexEntryFactory::from_sitemap_dates( $sitemaps, $date_to_modified );
		$collection = \Automattic\MSM_Sitemap\Infrastructure\Factories\SitemapIndexCollectionFactory::from_entries( $entries );

		$xml = new SimpleXMLElement( $xml_prefix . $stylesheet . '<sitemapindex xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></sitemapindex>' );
		foreach ( $collection->get_entries() as $entry ) {
			$sitemap      = $xml->addChild( 'sitemap' );
			$sitemap->loc = $entry->loc(); // manually set the child instead of addChild to prevent "unterminated entity reference" warnings due to encoded ampersands http://stackoverflow.com/a/555039/169478
			if ( $entry->lastmod() ) {
				$sitemap->lastmod = $entry->lastmod();
			}
		}
		$xml_string = $xml->asXML();

		/**
		 * Filter the XML to append to the sitemap index before the closing tag.
		 *
		 * Useful for adding in extra sitemaps to the index.
		 *
		 * @param string   $appended_xml The XML to append. Default empty string.
		 * @param int|bool $year         The year for which the sitemap index is being generated, or false for all years.
		 * @param array    $sitemaps     The sitemaps to be included in the index.
		 */
		$appended   = apply_filters( 'msm_sitemap_index_appended_xml', '', $year, $sitemaps );
		$xml_string = str_replace( '</sitemapindex>', $appended . '</sitemapindex>', $xml_string );

		/**
		 * Filter the whole generated sitemap index XML before output.
		 *
		 * @param string   $xml_string The sitemap index XML.
		 * @param int|bool $year       The year for which the sitemap index is being generated, or false for all years.
		 * @param array    $sitemaps   The sitemaps to be included in the index.
		 */
		$xml_string = apply_filters( 'msm_sitemap_index_xml', $xml_string, $year, $sitemaps );

		return $xml_string;
	}



	public static function get_sitemap_post_id( $year, $month, $day ) {
		$ymd = self::get_date_stamp( $year, $month, $day );

		$sitemap_args = array(
			'date_query'        => array(
				array(
					'before'    => sprintf( '%s 00:00:00', $ymd ),
					'after'     => sprintf( '%s 00:00:00', $ymd ),
					'inclusive' => true,
				),
			),
			'orderby'           => 'ID',
			'order'             => 'ASC',
			'posts_per_page'    => 1,
			'fields'            => 'ids',
			'post_type'         => self::SITEMAP_CPT,
			'no_found_rows'     => true,
			'update_term_cache' => false,
			'suppress_filters'  => false,
		);

		$sitemap_query = get_posts( $sitemap_args );

		if ( ! empty( $sitemap_query ) ) {
			return $sitemap_query[0];
		}

		return false;
	}

	/**
	 * Get XML for individual day
	 */
	public static function build_individual_sitemap_xml( $year, $month, $day ) {

		// Get XML for an individual day. Stored as full xml
		$sitemap_id = self::get_sitemap_post_id( $year, $month, $day );

		if ( $sitemap_id ) {
			$sitemap_content = get_post_meta( $sitemap_id, 'msm_sitemap_xml', true );
			// Return is now as it should be valid xml!
			return $sitemap_content;
		}
		/* There are no posts for this day */
		return false;
	}

	/**
	 * Get XML for a whole month by joining the stored daily sitemaps.
	 *
	 * @since 1.7.0
	 *
	 * @param int $year  The year.
	 * @param int $month The month.
	 * @return string|false The sitemap XML, or false if the month has no sitemaps.
	 */
	public static function build_monthly_sitemap_xml( $year, $month ) {
		// An invalid month would make WP_Date_Query throw a notice.
		if ( (int) $month < 1 || (int) $month > 12 ) {
			return false;
		}

		$sitemap_posts = get_posts(
			array(
				'post_type'              => self::SITEMAP_CPT,
				'date_query'             => array(
					array(
						'year'  => (int) $year,
						'month' => (int) $month,
					),
				),
				'orderby'                => array(
					'date' => 'ASC',
					'ID'   => 'ASC',
				),
				// One sitemap per day, with room for the odd duplicate.
				'posts_per_page'         => 100,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'suppress_filters'       => false,
			)
		);

		// Use the first sitemap of each day, the same one the daily URL serves.
		$daily_posts = array();
		foreach ( $sitemap_posts as $sitemap_post ) {
			if ( ! isset( $daily_posts[ $sitemap_post->post_date ] ) ) {
				$daily_posts[ $sitemap_post->post_date ] = $sitemap_post;
			}
		}

		// Leave out the days that are removed from the index, so their URLs do not come back here.
		/** This filter is documented in msm-sitemap.php */
		$allowed_dates = apply_filters( 'msm_sitemap_index', array_keys( $daily_posts ), Site::is_indexed_by_year() ? $year : false );
		$daily_posts   = array_intersect_key( $daily_posts, array_flip( (array) $allowed_dates ) );

		$merged    = null;
		$urlset    = null;
		$url_count = 0;

		$use_errors = libxml_use_internal_errors( true );

		foreach ( $daily_posts as $sitemap_post ) {
			$sitemap_content = get_post_meta( $sitemap_post->ID, 'msm_sitemap_xml', true );
			if ( empty( $sitemap_content ) ) {
				continue;
			}

			$doc = new DOMDocument();
			if ( ! $doc->loadXML( $sitemap_content ) ) {
				continue;
			}

			// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMDocument property names.
			$url_nodes = array();
			foreach ( $doc->documentElement->childNodes as $node ) {
				if ( XML_ELEMENT_NODE === $node->nodeType && 'url' === $node->localName ) {
					$url_nodes[] = $node;
				}
			}

			// The first day gives us the XML declaration, stylesheet and namespaces.
			if ( null === $merged ) {
				$merged = $doc;
				$urlset = $doc->documentElement;
				foreach ( $url_nodes as $node ) {
					$urlset->removeChild( $node );
				}
			}
			// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

			foreach ( $url_nodes as $node ) {
				// A single sitemap can not hold more than 50,000 URLs.
				if ( $url_count >= UrlSet::DEFAULT_MAX_ENTRIES ) {
					break 2;
				}
				$urlset->appendChild( $merged->importNode( $node, true ) );
				++$url_count;
			}
		}

		libxml_clear_errors();
		libxml_use_internal_errors( $use_errors );

		if ( null === $merged ) {
			return false;
		}

		return $merged->saveXML();
	}

	/**
	 * Build XML for output to clean up the template file
	 */
	public static function build_xml( $request = array() ) {
		$year  = $request['year'];
		$month = $request['month'];
		$day   = $request['day'];

		if ( ( false === $year || is_numeric( $year ) ) && false === $month && false === $day ) {
			$xml = self::build_root_sitemap_xml( $year );
		} elseif ( $year > 0 && $month > 0 && $day > 0 ) {
			$xml = self::build_individual_sitemap_xml( $year, $month, $day );
		} elseif ( $year > 0 && $month > 0 && false === $day && Site::is_indexed_by_month() ) {
			$xml = self::build_monthly_sitemap_xml( $year, $month );
		} else {
			/* Invalid options sent */
			return false;
		}
		return $xml;
	}

	public static function get_supported_post_types() {
		return apply_filters( 'msm_sitemap_entry_post_type', array( 'post' ) );
	}

	/**
	 * Retrieve supported post types for inclusion in sitemap.
	 *
	 * @return string[]
	 */
	private static function get_supported_post_types_in() {
		global $wpdb;

		$post_types          = self::get_supported_post_types();
		$post_types_prepared = array();

		foreach ( $post_types as $post_type ) {
			$post_types_prepared[] = $wpdb->prepare( '%s', $post_type );
		}

		return implode( ', ', $post_types_prepared );
	}

	/**
	 * Helper function for PHP ordering of posts by date, desc.
	 *
	 * @param object $post_a StdClass object, or WP_Post object to order.
	 * @param object $post_b StdClass object or WP_Post object to order.
	 *
	 * @return int
	 */
	private static function order_by_post_date( $post_a, $post_b ) {
		$a_date = strtotime( $post_a->post_date );
		$b_date = strtotime( $post_b->post_date );
		if ( $a_date === $b_date ) {
			return 0;
		}
		return ( $a_date < $b_date ) ? -1 : 1;
	}

	/**
	 * Handle post deletion/trashing to trigger sitemap updates.
	 *
	 * This method is called when a post is deleted or trashed. It queues
	 * sitemap updates to be processed by the existing 15-minute cron job,
	 * avoiding performance issues when many posts are deleted at once.
	 *
	 * @param int     $post_id The ID of the post being deleted/trashed.
	 * @param WP_Post $post    The post object (optional, only passed by deleted_post hook).
	 */
	public static function handle_post_deletion( $post_id, $post = null ) {
		// If post object is not provided, try to get it from the database
		if ( ! $post || ! is_a( $post, 'WP_Post' ) ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return;
			}
		}

		self::queue_sitemap_update_for_post( $post );
	}

	/**
	 * Handle post status changes to trigger sitemap updates.
	 *
	 * The modified posts cron only finds posts that currently have the sitemap
	 * status, so a post that is unpublished is never removed from its sitemap.
	 * A scheduled post going live does not change post_modified either, so it
	 * is never picked up. Queue the post's day whenever it enters or leaves
	 * the sitemap status.
	 *
	 * @param string  $new_status The new post status.
	 * @param string  $old_status The old post status.
	 * @param WP_Post $post       The post object.
	 */
	public static function handle_post_status_transition( $new_status, $old_status, $post ) {
		if ( $new_status === $old_status ) {
			return;
		}

		$sitemap_status = self::get_post_status();
		if ( $sitemap_status !== $new_status && $sitemap_status !== $old_status ) {
			return;
		}

		self::queue_sitemap_update_for_post( $post );
	}

	/**
	 * Handle post date changes to trigger sitemap updates.
	 *
	 * When a post in the sitemap is moved to another day, the old day still
	 * lists it until that day is rebuilt. Queue the old day, and the new day
	 * if the post is still in the sitemap.
	 *
	 * @param int     $post_id     The post ID.
	 * @param WP_Post $post_after  The post object after the update.
	 * @param WP_Post $post_before The post object before the update.
	 */
	public static function handle_post_date_change( $post_id, $post_after, $post_before ) {
		$sitemap_status = self::get_post_status();
		if ( $sitemap_status !== $post_before->post_status ) {
			return;
		}

		if ( substr( $post_before->post_date, 0, 10 ) === substr( $post_after->post_date, 0, 10 ) ) {
			return;
		}

		self::queue_sitemap_update_for_post( $post_before );

		if ( $sitemap_status === $post_after->post_status ) {
			self::queue_sitemap_update_for_post( $post_after );
		}
	}

	/**
	 * Queue a sitemap update for the day a post belongs to.
	 *
	 * @param WP_Post $post The post object.
	 */
	private static function queue_sitemap_update_for_post( $post ) {
		// Only process supported post types
		$supported_post_types = self::get_supported_post_types();
		if ( ! in_array( $post->post_type, $supported_post_types ) ) {
			return;
		}

		// Get the post date to determine the sitemap date
		$post_date                  = date( 'Y-m-d', strtotime( $post->post_date ) );
		list( $year, $month, $day ) = explode( '-', $post_date );

		// Validate the date
		if ( ! checkdate( (int) $month, (int) $day, (int) $year ) ) {
			return;
		}

		// We can either generate the sitemap immediately or queue it for processing by the existing cron job.

		// Immediately regenerate the sitemap for this date to ensure the deleted/trashed post is removed
		// self::generate_sitemap_for_date( $post_date );

		// Queue the sitemap update to be processed by the existing cron job
		do_action( 'msm_update_sitemap_for_year_month_date', array( $year, $month, $day ), time() );
	}
}
add_action( 'after_setup_theme', array( 'Metro_Sitemap', 'setup' ) );

register_activation_hook( __FILE__, array( 'Metro_Sitemap', 'clear_rewrite_rules' ) );
register_deactivation_hook( __FILE__, array( 'Metro_Sitemap', 'clear_rewrite_rules' ) );
