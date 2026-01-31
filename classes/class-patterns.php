<?php
/**
 * Patterns support for Blocks Everywhere
 *
 * Enables all blocks, patterns, and synced patterns (reusable blocks) in the frontend editor
 */

namespace Automattic\Blocks_Everywhere;

class Patterns {
	/**
	 * Initialize patterns support
	 */
	public static function init() {
		add_filter( 'blocks_everywhere_editor_settings', [ __CLASS__, 'configure_editor_settings' ], 20 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ], 100 );
		add_action( 'rest_api_init', [ __CLASS__, 'register_rest_endpoints' ], 10 );
		add_filter( 'map_meta_cap', [ __CLASS__, 'allow_public_wp_block_reading' ], 10, 4 );
	}

	/**
	 * Configure editor settings to enable all blocks and patterns
	 *
	 * @param array $settings Editor settings
	 * @return array Modified settings
	 */
	public static function configure_editor_settings( $settings ) {
		// Get all registered blocks to populate allowBlocks (must have values, not empty)
		$block_registry = \WP_Block_Type_Registry::get_instance();
		$all_blocks     = array_keys( $block_registry->get_all_registered() );

		// Set allowBlocks to all registered blocks (NOT empty array)
		$settings['iso']['blocks']['allowBlocks']    = $all_blocks;
		$settings['iso']['blocks']['disallowBlocks'] = array();

		// Enable the inserter sidebar to access blocks/patterns
		$settings['iso']['sidebar']['inserter'] = true;

		// Optionally enable inspector for block settings
		$settings['iso']['sidebar']['inspector'] = true;

		// Enable all embeds (or specify which ones you want)
		$settings['iso']['allowEmbeds'] = array(
			'youtube',
			'vimeo',
			'wordpress',
			'wordpress-tv',
			'videopress',
			'crowdsignal',
			'imgur',
			'twitter',
			'tiktok',
			'spotify',
			'soundcloud',
		);

		// Enable media uploads for users who can upload files
		if ( current_user_can( 'upload_files' ) ) {
			$settings['editor']['hasUploadPermissions'] = true;
			$settings['editor']['mediaUpload']          = true;
			$settings['editor']['allowedMimeTypes']     = get_allowed_mime_types();
			$settings['editor']['maxUploadFileSize']    = wp_max_upload_size();
		}

		// Enable the REST API - REQUIRED for Library component to fetch patterns
		$settings['iso']['allowApi'] = true;

		// Enable Block Directory to fetch remote patterns from WordPress.org
		$settings['editor']['__experimentalBlockDirectory'] = true;

		// Add reusable blocks (wp_block posts) so they can be inserted as synced patterns
		$settings['editor']['__experimentalReusableBlocks'] = self::get_reusable_blocks();

		return $settings;
	}

	/**
	 * Get all wp_block posts formatted as reusable blocks
	 *
	 * @return array Reusable blocks array
	 */
	private static function get_reusable_blocks() {
		$wp_block_posts = get_posts(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$reusable_blocks = array();
		foreach ( $wp_block_posts as $post ) {
			// Get the sync status - determines if it's a synced or unsynced pattern
			$sync_status = get_post_meta( $post->ID, 'wp_pattern_sync_status', true );
			if ( empty( $sync_status ) ) {
				$sync_status = ''; // Empty means synced (default), 'unsynced' means pattern overrides allowed
			}

			$reusable_blocks[] = array(
				'id'         => $post->ID,
				'title'      => array( 'raw' => $post->post_title ),
				'content'    => array( 'raw' => $post->post_content ),
				'status'     => $post->post_status,
				'syncStatus' => $sync_status,
				'wp_pattern_sync_status' => $sync_status, // Some versions use this
			);
		}

		return $reusable_blocks;
	}

	/**
	 * Get wp_block posts in REST API format for preloading
	 *
	 * @return array Blocks in REST format
	 */
	private static function get_preload_blocks() {
		$wp_block_posts = get_posts(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
			)
		);

		$preload_blocks = array();
		foreach ( $wp_block_posts as $post ) {
			$sync_status = get_post_meta( $post->ID, 'wp_pattern_sync_status', true );

			$preload_blocks[] = array(
				'id'      => (int) $post->ID,
				'date'    => $post->post_date,
				'date_gmt' => $post->post_date_gmt,
				'modified' => $post->post_modified,
				'modified_gmt' => $post->post_modified_gmt,
				'slug'    => $post->post_name,
				'status'  => $post->post_status,
				'type'    => 'wp_block', // Post type
				'link'    => get_permalink( $post->ID ),
				'title'   => array(
					'raw'      => $post->post_title,
					'rendered' => $post->post_title,
				),
				'content' => array(
					'raw'       => $post->post_content,
					'rendered'  => apply_filters( 'the_content', $post->post_content ),
					'protected' => false,
				),
				'excerpt' => array(
					'raw'       => '',
					'rendered'  => '',
					'protected' => false,
				),
				'author'  => (int) $post->post_author,
				'featured_media' => 0,
				'comment_status' => $post->comment_status,
				'ping_status' => $post->ping_status,
				'meta'    => array(
					'wp_pattern_sync_status' => $sync_status ?: '',
				),
				'wp_pattern_sync_status' => $sync_status ?: '',
				'_links'  => array(
					'self' => array(
						array( 'href' => rest_url( 'wp/v2/blocks/' . $post->ID ) ),
					),
				),
			);
		}

		return $preload_blocks;
	}

	/**
	 * Enqueue scripts and pass data to JavaScript
	 */
	public static function enqueue_scripts() {
		// Get all registered patterns and categories from the registry
		$patterns   = \WP_Block_Patterns_Registry::get_instance()->get_all_registered();
		$categories = \WP_Block_Pattern_Categories_Registry::get_instance()->get_all_registered();

		// Get reusable blocks for preloading
		$preload_blocks = self::get_preload_blocks();

		// Enqueue our patterns script
		wp_enqueue_script(
			'blocks-everywhere-patterns',
			plugins_url( 'build/patterns.js', dirname( __FILE__ ) ),
			array( 'blocks-everywhere-settings' ), // depends on settings being loaded
			\Automattic\Blocks_Everywhere\Blocks_Everywhere::VERSION,
			true
		);

		// Pass data to the script
		wp_localize_script(
			'blocks-everywhere-patterns',
			'blocksEverywherePatterns',
			array(
				'patterns'   => array_values( $patterns ),
				'categories' => array_values( $categories ),
				'blocks'     => $preload_blocks,
			)
		);
	}

	/**
	 * Register REST API endpoints for patterns
	 */
	public static function register_rest_endpoints() {
		// The /wp/v2/block-patterns/patterns endpoint
		if ( ! rest_get_server()->get_route_options( '/wp/v2/block-patterns/patterns' ) ) {
			register_rest_route(
				'wp/v2',
				'/block-patterns/patterns',
				array(
					'methods'             => 'GET',
					'callback'            => function () {
						$patterns = \WP_Block_Patterns_Registry::get_instance()->get_all_registered();
						return rest_ensure_response( array_values( $patterns ) );
					},
					'permission_callback' => '__return_true',
				)
			);
		}

		// The /wp/v2/block-patterns/categories endpoint
		if ( ! rest_get_server()->get_route_options( '/wp/v2/block-patterns/categories' ) ) {
			register_rest_route(
				'wp/v2',
				'/block-patterns/categories',
				array(
					'methods'             => 'GET',
					'callback'            => function () {
						$categories = \WP_Block_Pattern_Categories_Registry::get_instance()->get_all_registered();
						return rest_ensure_response( array_values( $categories ) );
					},
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/**
	 * Allow reading wp_block (reusable blocks/patterns) without authentication for published blocks
	 * This is CRITICAL for synced patterns to work in blocks-everywhere
	 *
	 * @param array  $caps    Required capabilities
	 * @param string $cap     Capability being checked
	 * @param int    $user_id User ID
	 * @param array  $args    Additional arguments
	 * @return array Modified capabilities
	 */
	public static function allow_public_wp_block_reading( $caps, $cap, $user_id, $args ) {
		// Allow reading published wp_block posts
		if ( 'read_post' === $cap || 'read' === $cap ) {
			if ( isset( $args[0] ) ) {
				$post = get_post( $args[0] );
				if ( $post && 'wp_block' === $post->post_type && 'publish' === $post->post_status ) {
					return array( 'read' ); // Everyone can read
				}
			}
		}

		return $caps;
	}
}

// Initialize the patterns class
Patterns::init();
