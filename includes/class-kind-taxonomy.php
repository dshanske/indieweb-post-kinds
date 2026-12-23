<?php
/**
 * Kind_Taxonomy class.
 *
 * @package Post_Kinds
 * @since   2.0.2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the kind taxonomy and sets its behavior.
 *
 * @since 2.0.2
 */
final class Kind_Taxonomy {
	/**
	 * Registered kinds, keyed by slug.
	 *
	 * @since 3.1.0
	 * @var Post_Kind[]
	 */
	private static $kinds = array();

	/**
	 * Whether the built-in kinds have been registered.
	 *
	 * @since 4.0.0
	 * @var bool
	 */
	private static $builtins_loaded = false;

	/**
	 * Loads the built-in kinds and adds the taxonomy's hooks.
	 *
	 * @since 2.0.2
	 */
	public static function init() {
		self::load_kinds();

		// Add the Correct Archive Title to Kind Archives.
		add_filter( 'get_the_archive_title', array( self::class, 'kind_archive_title' ), 10 );

		add_filter( 'get_the_archive_title_prefix', array( self::class, 'kind_archive_prefix' ), 10 );
		add_filter( 'get_the_archive_description', array( self::class, 'kind_archive_description' ), 10 );
		add_filter( 'document_title_parts', array( self::class, 'document_title_parts' ), 10 );

		// Keep the taxonomy's default term in step with the Default Kind setting.
		add_action( 'add_option_kind_default', array( self::class, 'sync_default_term' ) );
		add_action( 'update_option_kind_default', array( self::class, 'sync_default_term' ) );

		// Add Kind Permalinks.
		add_filter( 'post_link', array( self::class, 'kind_permalink' ), 10, 3 );
		add_filter( 'post_type_link', array( self::class, 'kind_permalink' ), 10, 3 );

		// Query Variable to Exclude Kinds from Feed.
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'pre_get_posts', array( self::class, 'kind_filter_query' ) );
		add_action( 'pre_get_posts', array( self::class, 'kind_photo_filter' ) );
		add_action( 'pre_get_posts', array( self::class, 'kind_alias_filter' ) );
		add_action( 'pre_get_posts', array( self::class, 'kind_firehose_query' ), 99 );

		// Keep the kinds hidden from search engines out of them.
		add_filter( 'wp_robots', array( self::class, 'wp_robots' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'sitemap_query_args' ), 10, 2 );

		// Add Dropdown.
		add_action( 'restrict_manage_posts', array( self::class, 'kind_dropdown' ), 10, 2 );

		// Add Links to Ping to the Webmention Sender.
		add_filter( 'webmention_links', array( self::class, 'webmention_links' ), 11, 2 );

		// Add Links to Enclosures if Appropriate.
		add_filter( 'enclosure_links', array( self::class, 'enclosure_links' ), 11, 2 );

		// Add Classes to Post.
		add_filter( 'post_class', array( self::class, 'post_class' ) );

		// Trigger Webmention on Change in Post Status.
		add_filter( 'transition_post_status', array( self::class, 'transition' ), 10, 3 );
		// On Post Save Set Post Format.
		add_action( 'save_post', array( self::class, 'post_formats' ), 99, 3 );

		// Create hook triggered by change of kind.
		add_action( 'set_object_terms', array( self::class, 'set_object_terms' ), 10, 6 );

		add_filter( 'single_post_title', array( self::class, 'single_post_title' ), 9, 2 );
		add_filter( 'the_title', array( self::class, 'the_title' ), 9, 2 );
		add_filter( 'get_sample_permalink', array( self::class, 'get_sample_permalink' ), 12, 5 );

		add_action( 'rest_api_init', array( self::class, 'rest_kind' ) );

		add_filter( 'embed_template_hierarchy', array( self::class, 'embed_template_hierarchy' ) );
		add_filter( 'template_include', array( self::class, 'template_include' ) );

		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Uses the kind photos template for photo archives, if the theme has one.
	 *
	 * @since 3.4.14
	 *
	 * @param string $template Path of the template to include.
	 * @return string Path of the template to include.
	 */
	public static function template_include( $template ) {
		global $wp_query;

		// Only use this template for archive pages.
		if ( is_singular() ) {
			return $template;
		}
		// if this is not a request for 'kind_photos'.
		if ( ! isset( $wp_query->query_vars['kind_photos'] ) ) {
					return $template;
		}
		$photo_template = locate_template( 'kind-photos.php' );
		if ( '' !== $photo_template ) {
			return $photo_template;
		}
		return $template;
	}

	/**
	 * Register the Route.
	 *
	 * @since 3.3.4
	 */
	public static function register_routes() {
		register_rest_route(
			'post-kinds/1.0',
			'/fields',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'read' ),
					'args'                => array(
						'kind' => array(
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
					// For editor tools: only users who can write posts need it.
					'permission_callback' => function () {
						return current_user_can( 'edit_posts' );
					},
				),
			)
		);
	}

	/**
	 * Returns a kind's registration info for the post-kinds/1.0/fields route.
	 *
	 * @since 3.3.4
	 *
	 * @param WP_REST_Request $request Request, with the kind slug (or all) in kind.
	 * @return Post_Kind|Post_Kind[]|WP_Error The kind, all kinds, or an error for an unknown kind.
	 */
	public static function read( $request ) {
		$kind = $request->get_param( 'kind' );
		$info = self::get_kind_info( $kind, 'all' );
		if ( false === $info ) {
			return new WP_Error( 'rest_post_kind_not_found', __( 'Unknown post kind.', 'indieweb-post-kinds' ), array( 'status' => 404 ) );
		}
		return $info;
	}


	/**
	 * Add our query variables to query_vars list.
	 *
	 * @since 3.2.4
	 *
	 * @access public
	 *
	 * @param array $qvars Current query_vars.
	 * @return array
	 */
	public static function query_vars( $qvars ) {
		$qvars[] = 'exclude';
		$qvars[] = 'exclude_terms';
		$qvars[] = 'kind_photos';
		$qvars[] = 'kind_firehose';
		return $qvars;
	}

	/**
	 * Filter the query for our post kinds.
	 *
	 * @since 3.4.14
	 *
	 * @access public
	 *
	 * @param WP_Query $query The query.
	 * @return WP_Query The query.
	 */
	public static function kind_photo_filter( $query ) {
		// check if the user is requesting an admin page.
		if ( is_admin() || ! $query->is_main_query() ) {
			return $query;
		}
		$photos = get_query_var( 'kind_photos' );
		// Return if  not set.
		if ( $photos ) {
			$query->set( 'posts_per_page', 30 );
			$query->is_archive      = true;
			$query->is_comment_feed = false;
			$query->is_home         = false;
			// Set for posts with images in their content or a photo property; see Kind_Media_Metadata::update_photo_flag().
			$query->set(
				'meta_query',
				array(
					array(
						'key'     => '_kind_has_photo',
						'compare' => 'EXISTS',
					),
				)
			);
		}
		return $query;
	}

	/**
	 * Filter the query for our post kinds.
	 *
	 * @since 3.2.4
	 *
	 * @access public
	 *
	 * @param WP_Query $query The query.
	 * @return WP_Query The query.
	 */
	public static function kind_filter_query( $query ) {
		// check if the user is requesting an admin page.
		if ( is_admin() || ! $query->is_main_query() ) {
			return $query;
		}
		$exclude = get_query_var( 'exclude' );
		// Return if both are not set.
		if ( ! taxonomy_exists( $exclude ) ) {
			return $query;
		}
		$filter = get_query_var( 'exclude_terms' );
		if ( empty( $filter ) ) {
			return $query;
		}
		$filter   = explode( ',', $filter );
		$operator = 'NOT IN';
		$query->set(
			'tax_query',
			array(
				array(
					'taxonomy' => $exclude,
					'field'    => 'slug',
					'terms'    => $filter,
					'operator' => $operator,
				),
			)
		);
		return $query;
	}

	/**
	 * Filter the main query for post kinds.
	 *
	 * @since 3.6.0
	 *
	 * @access public
	 *
	 * @param WP_Query $query The query.
	 * @return WP_Query The query.
	 */
	public static function kind_firehose_query( $query ) {

		// check if the user is requesting an admin page.
		if ( is_admin() || ! $query->is_main_query() ) {
			return $query;
		}

		$filter = get_query_var( 'kind_firehose' );
		if ( ! empty( $filter ) ) {
			$query->is_archive      = true;
			$query->is_comment_feed = false;
			$query->is_home         = false;
			$query->is_front_page   = false;
			$query->is_single       = false;
			$query->is_posts_page   = false;

			return $query;
		}

		if ( $query->is_archive() ) {
			return $query;
		}

		$firehose = get_option( 'kind_firehose' );
		if ( empty( $firehose ) || ! is_array( $firehose ) ) {
			return $query;
		}

		$tax_query = array(
			array(
				'taxonomy' => 'kind',
				'field'    => 'slug',
				'terms'    => $firehose,
				'operator' => 'IN',
			),
		);
		// Posts without a kind are shown too. The upgrade routine gives them one,
		// so the costly NOT EXISTS clause is only needed until it completes.
		if ( Kind_Upgrade::is_pending() ) {
			$tax_query['relation'] = 'OR';
			$tax_query[]           = array(
				'taxonomy' => 'kind',
				'operator' => 'NOT EXISTS',
			);
		}
		$query->set( 'tax_query', $tax_query );
		return $query;
	}

	/**
	 * Asks search engines not to list a post whose kind is hidden from them.
	 *
	 * @since 4.0.3
	 *
	 * @param array $robots Robots directives.
	 * @return array Robots directives.
	 */
	public static function wp_robots( $robots ) {
		if ( ! is_singular( 'post' ) ) {
			return $robots;
		}
		$hidden = get_option( 'kind_noindex' );
		if ( is_array( $hidden ) && in_array( get_post_kind_slug( get_queried_object_id() ), $hidden, true ) ) {
			$robots['noindex'] = true;
			unset( $robots['index'] );
		}
		return $robots;
	}

	/**
	 * Leaves posts whose kind is hidden from search engines out of the WordPress sitemap.
	 *
	 * @since 4.0.3
	 *
	 * @param array  $args      WP_Query arguments.
	 * @param string $post_type Post type of the sitemap.
	 * @return array WP_Query arguments.
	 */
	public static function sitemap_query_args( $args, $post_type ) {
		$hidden = get_option( 'kind_noindex' );
		if ( 'post' !== $post_type || empty( $hidden ) || ! is_array( $hidden ) ) {
			return $args;
		}
		$exclude = array(
			'taxonomy' => 'kind',
			'field'    => 'slug',
			'terms'    => $hidden,
			'operator' => 'NOT IN',
		);
		// Nest any existing query, so its relation still applies only to itself.
		$args['tax_query'] = empty( $args['tax_query'] ) ? array( $exclude ) : array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Only runs for sitemaps, when kinds are hidden.
			'relation' => 'AND',
			$args['tax_query'],
			$exclude,
		);
		return $args;
	}

	/**
	 * Allows for some pre-defined aliases
	 *
	 * @since 3.4.19
	 *
	 * @access public
	 *
	 * @param WP_Query $query The query.
	 * @return WP_Query The query.
	 */
	public static function kind_alias_filter( $query ) {
		if ( empty( get_query_var( 'kind' ) ) ) {
			return $query;
		}

		$kind = get_query_var( 'kind' );
		if ( 'food' === $kind ) {
			$query->set( 'kind', 'eat,drink' );
		}
		if ( 'reaction' === $kind ) {
			$query->set( 'kind', 'bookmark,repost,like,favorite' );
		}
		if ( 'media' === $kind ) {
			$query->set( 'kind', 'watch,read,listen,play' );
		}
		return $query;
	}

	/**
	 * Register our REST API endpoint for post kinds.
	 *
	 * @since 3.1.0
	 *
	 * @access public
	 */
	public static function rest_kind() {
		register_rest_field(
			'post',
			'kind',
			array(
				'get_callback'    => array( self::class, 'get_rest_post_kind' ),
				'update_callback' => array( self::class, 'set_rest_post_kind' ),
				'schema'          => array(
					'description' => __( 'The post kind, or false if the post has none.', 'indieweb-post-kinds' ),
					// False is only returned, never accepted: the enum allows kind slugs alone.
					'type'        => array( 'string', 'boolean' ),
					'enum'        => self::get_kind_list(),
					'context'     => array( 'view', 'edit' ),
				),
			)
		);
	}

	/**
	 * Adds the post's kind to the embed template hierarchy.
	 *
	 * A post embedded on another site (WordPress post embeds) uses
	 * embed-{post_type}-{kind}.php from the theme if there is one, such as
	 * embed-post-like.php, before core's embed templates.
	 *
	 * @since 3.1.2
	 * @since 4.0.2 Uses the kind's slug. The template named after the kind's
	 *              translated name (embed-post-Like.php), used before, is still
	 *              found, after it.
	 *
	 * @param string[] $templates Template file names.
	 * @return string[]
	 */
	public static function embed_template_hierarchy( $templates ) {
		$object = get_queried_object();
		if ( empty( $object->post_type ) ) {
			return $templates;
		}
		$slug = get_post_kind_slug( $object );
		if ( ! $slug ) {
			return $templates;
		}
		$kind_templates = array( "embed-{$object->post_type}-{$slug}.php" );
		// Before 4.0.2 the template was named after the kind's translated singular name.
		$name = get_post_kind( $object );
		if ( $name && $name !== $slug ) {
			$kind_templates[] = "embed-{$object->post_type}-{$name}.php";
		}
		return array_merge( $kind_templates, $templates );
	}

	/**
	 * Generate a sample permalink for a post.
	 *
	 * @since 3.2.2
	 *
	 * @access public
	 *
	 * @param string  $permalink Current permalink.
	 * @param int     $post_id   Post ID.
	 * @param string  $title     Current post title.
	 * @param string  $name      Current post name.
	 * @param WP_Post $post      Post object.
	 * @return mixed
	 */
	public static function get_sample_permalink( $permalink, $post_id, $title, $name, $post ) {
		if ( 'publish' === $post->post_status || ! empty( $post->post_title ) ) {
			return $permalink;
		}
		// Only kick in if the permalink would be the post_id otherwise.
		if ( is_numeric( $permalink[1] ) && $post_id === (int) $permalink[1] ) {
			$excerpt = self::get_excerpt( $post );
			$excerpt = sanitize_title( mb_strimwidth( wp_strip_all_tags( $excerpt ), 0, 40 ) );
			if ( ! empty( $excerpt ) ) {
				$permalink[1] = wp_unique_post_slug( $excerpt, $post_id, $post->post_status, $post->post_type, $post->post_parent );
			}
		}
		return $permalink;
	}

	/**
	 * Generate a post title.
	 *
	 * @since 3.3.3
	 *
	 * @access public
	 *
	 * @param int|WP_Post $post   Post ID or post object.
	 * @param int         $length Optional. Maximum length of the title. Default 40.
	 * @return string|null The title, or null if the post does not exist.
	 */
	public static function generate_title( $post, $length = 40 ) {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return null;
		}
		$kind    = get_post_kind_slug( $post );
		$excerpt = wp_strip_all_tags( self::get_excerpt( $post ) );
		if ( ! in_array( $kind, array( 'note', 'article' ), true ) || ! $kind ) {
			$kind_post = new Kind_Post( $post );
			$cite      = $kind_post->get_cite();
			// Citations are stored as a list; use the first.
			if ( wp_is_numeric_array( $cite ) && 1 === count( $cite ) ) {
				$cite = $cite[0];
			}
			if ( class_exists( '\\ParseThis\\MF2_Utils' ) && \ParseThis\MF2_Utils::is_microformat( $cite ) ) {
				if ( array_key_exists( 'name', $cite['properties'] ) ) {
					$excerpt = $cite['properties']['name'];
					if ( is_array( $excerpt ) ) {
						$excerpt = $excerpt[0];
					}
				}
			}
		}
		return mb_strimwidth( $excerpt, 0, $length, '...' );
	}

	/**
	 * Filter the post title. Add a symbol at the end if generated title.
	 *
	 * @since 3.0.9
	 *
	 * @access public
	 *
	 * @param string $title   Current post title.
	 * @param int    $post_id Post ID.
	 * @return string
	 */
	public static function the_title( $title, $post_id ) {
		if ( ! $title && is_admin() ) {
			$title = self::generate_title( $post_id, 60 );
			if ( '' === $title ) {
				$title = '&diams;'; }
		}
		$post_kind = get_post_kind( $post_id );
		if ( get_option( 'kind_title' ) && '' !== $post_kind ) {
			if ( is_feed() && empty( $title ) ) {
				$title = sprintf( '[%1$s] %2$s', $post_kind, self::generate_title( $post_id, 60 ) );
			}
		} elseif ( empty( $title ) && is_comment_feed() ) {
			// Comment feed items read "Comment on <title> by <author>"; name untitled posts.
			$title = self::generate_title( $post_id, 60 );
		}
		return $title;
	}

	/**
	 * Filter the single post title.
	 *
	 * @since 3.3.3
	 *
	 * @access public
	 *
	 * @param string  $title Current post title.
	 * @param WP_Post $post  Post object.
	 * @return string
	 */
	public static function single_post_title( $title, $post ) {
		if ( ! is_single() ) {
			return $title;
		}

		if ( empty( $title ) ) {
			$title = self::generate_title( $post );
		}
		$post_kind = get_post_kind( $post );
		if ( get_option( 'kind_title' ) && '' !== $post_kind && $post_kind ) {
			$title = '[' . $post_kind . '] ' . $title;
		}
		return $title;
	}


	/**
	 * Filter the post excerpt.
	 *
	 * @since 3.2.0
	 *
	 * @access public
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	public static function get_excerpt( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return '';
		}
		if ( ! empty( $post->post_excerpt ) ) {
			return $post->post_excerpt;
		}
		return $post->post_content;
	}

	/**
	 * Set our post object terms.
	 *
	 * @since 3.0.8
	 *
	 * @access public
	 *
	 * @param object $object_id  Current object ID.
	 * @param array  $terms      Array of object terms.
	 * @param array  $tt_ids     Array of term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy slug.
	 * @param bool   $append     If terms should be appended or overwrite.
	 * @param array  $old_tt_ids Array of original trem taxonomy IDs.
	 */
	public static function set_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		if ( empty( $tt_ids ) && empty( $old_tt_ids ) ) {
			return;
		}
		if ( 'kind' === $taxonomy ) {
			$old_term = get_term_by( 'term_taxonomy_id', array_pop( $old_tt_ids ), 'kind' );
			$old_term = $old_term instanceof WP_Term ? $old_term->slug : '';
			$new_term = get_term_by( 'term_taxonomy_id', array_pop( $tt_ids ), 'kind' );
			$new_term = $new_term instanceof WP_Term ? $new_term->slug : '';
			if ( $old_term !== $new_term ) {
				/**
				 * Fires when a post's kind changes.
				 *
				 * @since 3.0.8
				 *
				 * @param int    $object_id Post ID.
				 * @param string $old_term  Slug of the previous kind, or an empty string if there was none.
				 * @param string $new_term  Slug of the new kind, or an empty string if the kind was removed.
				 */
				do_action( 'change_kind', $object_id, $old_term, $new_term );
			}
		}
	}

	/**
	 * To Be Run on Plugin Activation.
	 */
	/**
	 * Registers the built-in kinds, once.
	 *
	 * Called from init() and on activation. A plugin is activated after
	 * plugins_loaded and init have run for the request, so neither the kinds
	 * nor the register_post_kind() function (kind-functions.php) would
	 * otherwise be loaded when the kind terms are created.
	 *
	 * @since 4.0.0
	 */
	public static function load_kinds() {
		if ( self::$builtins_loaded ) {
			return;
		}
		self::$builtins_loaded = true;
		if ( ! function_exists( 'register_post_kind' ) ) {
			require_once plugin_dir_path( __FILE__ ) . 'kind-functions.php';
		}
		require plugin_dir_path( __FILE__ ) . 'register-kinds.php';
	}

	/**
	 * Creates the kind terms on activation.
	 *
	 * Stops with an error if the IndieWeb Taxonomy plugin, which Post Kinds
	 * replaces, is active.
	 *
	 * @since 2.0.2
	 */
	public static function activate_kinds() {
		if ( function_exists( 'iwt_plugin_notice' ) ) {
			deactivate_plugins( plugin_basename( dirname( __DIR__ ) . '/indieweb-post-kinds.php' ) );
			wp_die( esc_html__( 'Post Kinds replaces the IndieWeb Taxonomy plugin. Deactivate IndieWeb Taxonomy, then activate Post Kinds.', 'indieweb-post-kinds' ) );
		}
		self::load_kinds();
		self::register();
		self::kind_defaultterms();
		flush_rewrite_rules();
	}

	/**
	 * Returns the rewrite regex for the pagination part of a URL.
	 *
	 * @since 3.5.0
	 *
	 * @return string The regex, such as 'page/?([0-9]{1,})'.
	 */
	public static function get_pagination_regex() {
		global $wp_rewrite;
		return $wp_rewrite->pagination_base . '/?([0-9]{1,})';
	}

	/**
	 * Returns the rewrite regex for the feed part of a URL.
	 *
	 * @since 3.5.0
	 *
	 * @param bool $with_base Optional. Whether to start with the feed base ('feed/'). Default true.
	 * @return string The regex, such as 'feed/(feed|rdf|rss|rss2|atom)'.
	 */
	public static function get_feed_regex( $with_base = true ) {
		global $wp_rewrite;
		// Build a regex to match the feed section of URLs, something like (feed|atom|rss|rss2)/?.
		$feedregex2 = '';
		foreach ( (array) $wp_rewrite->feeds as $feed_name ) {
			$feedregex2 .= $feed_name . '|';
		}

		$feedregex2 = '(' . trim( $feedregex2, '|' ) . ')';
		return ( $with_base ) ? $wp_rewrite->feed_base . '/' . $feedregex2 : $feedregex2;
	}

	/**
	 * Joins regex parts into a rewrite rule pattern.
	 *
	 * @since 3.5.0
	 *
	 * @param string[] $elements Parts of the pattern, in order.
	 * @return string The parts joined by slashes and ending in '?$', or an empty string if there are none.
	 */
	public static function generate_permastruct( $elements ) {
		if ( empty( $elements ) || ! is_array( $elements ) ) {
			return '';
		}
		$elements[] = '?$';
		return implode( '/', $elements );
	}

	/**
	 * Returns the start of kind archive URLs, as in /kind/like/.
	 *
	 * Set as the Kind base on Settings > Permalinks.
	 *
	 * @since 4.0.0
	 *
	 * @return string The base. Default 'kind'.
	 */
	public static function get_kind_base() {
		$base = get_option( 'kind_base', '' );
		$base = is_string( $base ) && '' !== $base ? $base : 'kind';
		/**
		 * Filters the start of kind archive URLs, as in /kind/like/.
		 *
		 * The Kind base on Settings > Permalinks sets it. Flush rewrite rules after
		 * changing this.
		 *
		 * @since 4.0.0
		 *
		 * @param string $base The base. Default the Kind base setting, or 'kind'.
		 */
		return (string) apply_filters( 'kind_base_slug', $base );
	}

	/**
	 * Register the custom taxonomy for kinds.
	 *
	 * @since 2.0.2
	 */
	public static function register() {
		$labels = array(
			'name'                       => _x( 'Kinds', 'taxonomy general name', 'indieweb-post-kinds' ),
			'singular_name'              => _x( 'Kind', 'taxonomy singular name', 'indieweb-post-kinds' ),
			'search_items'               => _x( 'Search Kinds', 'search locations', 'indieweb-post-kinds' ),
			'popular_items'              => _x( 'Popular Kinds', 'popular kinds', 'indieweb-post-kinds' ),
			'all_items'                  => _x( 'All Kinds', 'all taxonomy items', 'indieweb-post-kinds' ),
			'parent_item'                => _x( 'Parent Kind', 'taxonomy parent item', 'indieweb-post-kinds' ),
			'parent_item_colon'          => _x( 'Parent Kind:', 'taxonomy parent item with colon', 'indieweb-post-kinds' ),
			'desc_field_description'     => __( 'This will appear on archives as the description if your theme supports', 'indieweb-post-kinds' ),
			'edit_item'                  => _x( 'Edit Kind', 'edit taxonomy item', 'indieweb-post-kinds' ),
			'view_item'                  => _x( 'View Kind', 'view taxonomy item', 'indieweb-post-kinds' ),
			'update_item'                => _x( 'Update Kind', 'update taxonomy item', 'indieweb-post-kinds' ),
			'add_new_item'               => _x( 'Add New Kind', 'add taxonomy item', 'indieweb-post-kinds' ),
			'new_item_name'              => _x( 'New Kind', 'new taxonomy item', 'indieweb-post-kinds' ),
			'separate_items_with_commas' => _x( 'Separate kinds with commas', 'separate kinds with commas', 'indieweb-post-kinds' ),
			'add_or_remove_items'        => _x( 'Add or remove kinds', 'add or remove items', 'indieweb-post-kinds' ),
			'choose_from_most_used'      => _x( 'Choose from the most used kinds', 'choose most used', 'indieweb-post-kinds' ),
			'not_found'                  => _x( 'No kinds found', 'no kinds found', 'indieweb-post-kinds' ),
			'no_terms'                   => _x( 'No kinds', 'no kinds', 'indieweb-post-kinds' ),
			'back_to_items'              => __( 'Back to Kinds', 'indieweb-post-kinds' ),
			'item_link'                  => __( 'Kind Link', 'indieweb-post-kinds' ),
			'item_link_description'      => __( 'A link to a kind', 'indieweb-post-kinds' ),
		);

		// The slug is used as the name too: core finds the default term by name, and a translated name would not match.
		$default_kind = get_option( 'kind_default', 'note' );

		$args = array(
			'labels'             => $labels,
			'public'             => true,
			'publicly_queryable' => true,
			'hierarchical'       => false,
			'show_ui'            => true,
			'show_in_menu'       => WP_DEBUG,
			'show_in_nav_menus'  => true,
			'show_in_rest'       => false,
			'show_tagcloud'      => true,
			'show_in_quick_edit' => false,
			'show_admin_column'  => true,
			'meta_box_cb'        => array( self::class, 'select_metabox' ),
			'rewrite'            => array( 'slug' => self::get_kind_base() ),
			'query_var'          => true,
			'default_term'       => array(
				'name' => $default_kind,
				'slug' => $default_kind,
			),

		);
		register_taxonomy( 'kind', array( 'post' ), $args );
		add_permastruct( 'kind_date', self::get_kind_base() . '/%kind%/%year%/%monthnum%/' );

		/**
		 * Filters the taxonomies that get kind archive rewrite rules.
		 *
		 * Each taxonomy gets rules for /kind/{kind}/{taxonomy}/{term}/, where kind is the Kind base. Rewrite rules
		 * are flushed when the plugin is activated or updated; flush them yourself
		 * (Settings > Permalinks > Save) after changing this.
		 *
		 * @since 3.4.15
		 *
		 * @param string[] $taxonomies Taxonomy names. Default 'post_tag', 'category' and 'series'.
		 */
		$kind_rewrite_taxonomies = apply_filters( 'kind_rewrite_taxonomies', array( 'post_tag', 'category', 'series' ) );

		// For each kind, support filtering by other taxonomies.
		foreach ( $kind_rewrite_taxonomies as $taxonomy ) {
			add_permastruct( 'kind_' . $taxonomy, self::get_kind_base() . '/%kind%/' . $taxonomy . '/%' . $taxonomy . '%' );
		}

		/**
		 * Filters the URL slug for archives that exclude kinds, as in /exclude/kind/{kinds}/.
		 *
		 * Flush rewrite rules after changing this.
		 *
		 * @since 3.4.15
		 *
		 * @param string $slug Slug. Default 'exclude'.
		 */
		$kind_exclude_slug = apply_filters( 'kind_exclude_slug', 'exclude' );

		add_rewrite_tag( '%kind_exclude%', '([^/]*)', 'exclude=' );
		add_rewrite_tag( '%kind_exclude_terms%', '([a-z,]+)', 'exclude_terms=' );
		add_permastruct( 'kind_excludes', $kind_exclude_slug . '/%kind_exclude%/%kind_exclude_terms%' );

		/**
		 * Filters the URL slug for the archive of posts with photos.
		 *
		 * Flush rewrite rules after changing this.
		 *
		 * @since 3.4.15
		 *
		 * @param string $slug Slug. Default 'photos'.
		 */
		$kind_photos_slug   = apply_filters( 'kind_photos_slug', 'photos' );
		/**
		 * Filters the URL slug for the firehose feed, which includes every kind.
		 *
		 * Flush rewrite rules after changing this.
		 *
		 * @since 3.6.0
		 *
		 * @param string $slug Slug. Default 'firehose'.
		 */
		$kind_firehose_slug = apply_filters( 'kind_firehose_slug', 'firehose' );

		$year_regex       = '([0-9]{4})';
		$month_regex      = '([0-9]{2})';
		$day_regex        = '([0-9]{1,})';
		$pagination_regex = self::get_pagination_regex();
		$feed_regex       = self::get_feed_regex();
		$feed_regex2      = self::get_feed_regex( false );

		// Year Archives for Photos.
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug, $year_regex, $pagination_regex ) ),
			'index.php?year=$matches[1]&paged=$matches[2]&kind_photos=1',
			'top'
		);
		add_rewrite_rule(
			implode( '/', array( $kind_photos_slug, $year_regex, '?$' ) ),
			'index.php?year=$matches[1]&kind_photos=1',
			'top'
		);

		// Year and Month Archive for Photos.
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug, $year_regex, $month_regex, $pagination_regex ) ),
			'index.php?year=$matches[1]&monthnum=$matches[2]&paged=$matches[3]&kind_photos=1',
			'top'
		);
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug, $year_regex, $month_regex ) ),
			'index.php?year=$matches[1]&monthnum=$matches[2]&kind_photos=1',
			'top'
		);

		// Year and Month And Day Archive for Photos.
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug, $year_regex, $month_regex, $day_regex, $pagination_regex ) ),
			'index.php?year=$matches[1]&monthnum=$matches[2]&day=$matches[3]&paged=$matches[4]&kind_photos=1',
			'top'
		);
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug, $year_regex, $month_regex, $day_regex ) ),
			'index.php?year=$matches[1]&monthnum=$matches[2]&day=$matches[3]&kind_photos=1',
			'top'
		);

		// Month And Day Archive for Photos.
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug, $month_regex, $day_regex, $pagination_regex ) ),
			'index.php?monthnum=$matches[1]&day=$matches[2]&paged=$matches[3]&kind_photos=1',
			'top'
		);
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug, $month_regex, $day_regex ) ),
			'index.php?monthnum=$matches[1]&day=$matches[2]&kind_photos=1',
			'top'
		);

		// Root Photos Feed.
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug, $feed_regex2 ) ),
			'index.php?feed=$matches[1]&kind_photos=1',
			'top'
		);
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug, $feed_regex ) ),
			'index.php?feed=$matches[1]&kind_photos=1',
			'top'
		);

		// Root Photos Pagination.
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug, $pagination_regex ) ),
			'index.php?kind_photos=1&paged=$matches[1]',
			'top'
		);

		// Root Photos.
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_photos_slug ) ),
			'index.php?kind_photos=1',
			'top'
		);

		// Root Firehose Pagination.
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_firehose_slug, $pagination_regex ) ),
			'index.php?kind_firehose=1&paged=$matches[1]',
			'top'
		);

		// Root Firehose Feed.
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_firehose_slug, $feed_regex ) ),
			'index.php?kind_firehose=1&feed=$matches[1]',
			'top'
		);
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_firehose_slug, $feed_regex2 ) ),
			'index.php?kind_firehose=1&feed=$matches[1]',
			'top'
		);

		// Root Firehose.
		add_rewrite_rule(
			self::generate_permastruct( array( $kind_firehose_slug ) ),
			'index.php?kind_firehose=1',
			'top'
		);
	}

	/**
	 * Points the kind taxonomy's default term at the Default Kind setting.
	 *
	 * Core sets the default term when the taxonomy is registered; this applies a
	 * change to the setting within the same request.
	 *
	 * @since 4.0.0
	 */
	public static function sync_default_term() {
		$term = get_term_by( 'slug', get_option( 'kind_default', 'note' ), 'kind' );
		if ( $term ) {
			update_option( 'default_term_kind', $term->term_id );
		}
	}

	/**
	 * Sets up Default Terms for Kind Taxonomy.
	 *
	 * Creates a term for each registered kind that has none, and updates the
	 * name and description of terms that differ from the kind's, for example
	 * after a translation changes. Terms that already match are not written.
	 *
	 * @since 2.0.2
	 */
	public static function kind_defaultterms() {
		$existing = get_terms(
			array(
				'taxonomy'   => 'kind',
				'hide_empty' => false,
			)
		);
		$existing = is_wp_error( $existing ) ? array() : array_column( $existing, null, 'slug' );
		foreach ( self::get_kind_list() as $term ) {
			if ( ! isset( $existing[ $term ] ) ) {
				self::create_post_kind( $term );
				continue;
			}
			$kind = self::get_post_kind_info( $term );
			if ( $kind && ( $existing[ $term ]->name !== $kind->singular_name || $existing[ $term ]->description !== $kind->description ) ) {
				self::update_post_kind( $term );
			}
		}
	}

	/**
	 * Update our post kind if the term already exists.
	 *
	 * @since 3.1.0
	 *
	 * @access private
	 *
	 * @param string $term Post kind slug.
	 */
	private static function update_post_kind( $term ) {
		$t = get_term_by( 'slug', $term, 'kind' );
		if ( ! $t ) {
			return self::create_post_kind( $term );
		}
		$kind = self::get_post_kind_info( $term );
		if ( $kind ) {
			wp_update_term(
				$t->term_id,
				'kind',
				array(
					'name'        => $kind->singular_name,
					'description' => $kind->description,
					'slug'        => $term,
				)
			);
		}
	}

	/**
	 * Create our post kind term.
	 *
	 * @since 3.1.0
	 *
	 * @access private
	 *
	 * @param string $term Post kind slug.
	 */
	private static function create_post_kind( $term ) {
		$kind = self::get_post_kind_info( $term );
		if ( $kind ) {
			// The first argument is the term name; wp_insert_term() has no 'name' argument.
			wp_insert_term(
				$kind->singular_name,
				'kind',
				array(
					'description' => $kind->description,
					'slug'        => $term,
				)
			);
		}
	}

	/**
	 * Filter our post kind permalink.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 *
	 * @param string $permalink Permalink string to filter.
	 * @param int    $post_id   Post ID.
	 * @param bool   $leavename Whether or not to leave the post name.
	 * @return mixed
	 */
	public static function kind_permalink( $permalink, $post_id, $leavename ) {
		if ( false === strpos( $permalink, '%kind%' ) ) {
			return $permalink; }

		// Get post.
		$post = get_post( $post_id );
		if ( ! $post ) {
			return $permalink; }

		// Get taxonomy terms; get_the_terms() uses the term cache the main query primes.
		$terms = get_the_terms( $post, 'kind' );
		if ( is_array( $terms ) && ! empty( $terms ) && is_object( $terms[0] ) ) {
			$taxonomy_slug = $terms[0]->slug;
		} else {
			$taxonomy_slug = 'note'; }
		return str_replace( '%kind%', $taxonomy_slug, $permalink );
	}

	/**
	 * Returns the terms the main query is for, such as the kinds of a kind archive.
	 *
	 * Terms are looked up by the field the query used: archives linked by ID
	 * (?cat=5, ?tag_id=5) record term IDs, others slugs. Terms that don't
	 * exist are left out.
	 *
	 * @since 3.0.3
	 * @since 4.0.2 Uses the query's field, and returns only terms that exist.
	 *
	 * @return WP_Term[] The terms.
	 */
	public static function get_terms_from_query() {
		global $wp_query;
		$terms = array();
		if ( empty( $wp_query->tax_query->queried_terms ) ) {
			return $terms;
		}
		foreach ( $wp_query->tax_query->queried_terms as $tax => $queried ) {
			if ( empty( $queried['terms'] ) || ! is_array( $queried['terms'] ) ) {
				continue;
			}
			$field = isset( $queried['field'] ) && in_array( $queried['field'], array( 'slug', 'name', 'term_id', 'term_taxonomy_id' ), true ) ? $queried['field'] : 'slug';
			foreach ( $queried['terms'] as $value ) {
				$term = get_term_by( $field, $value, $tax );
				if ( $term instanceof WP_Term ) {
					$terms[] = $term;
				}
			}
		}
		return $terms;
	}

	/**
	 * Filters the post kind archive prefix.
	 * Prefix Introduced in WP5.5
	 *
	 * @since 3.5.0
	 *
	 * @access public
	 *
	 * @param string $prefix Archive title prefix.
	 * @return string|void
	 */
	public static function kind_archive_prefix( $prefix ) {
		if ( is_tax() || is_category() || is_tag() ) {
			$terms = self::get_terms_from_query();
			$tax   = $terms ? get_taxonomy( $terms[0]->taxonomy ) : false;
			if ( ! $tax ) {
				return $prefix;
			}
			return ( 1 === count( $terms ) ? $tax->labels->singular_name : $tax->labels->name ) . ':';
		}
		return $prefix;
	}

	/**
	 * Filters the post kind archive title.
	 * Original Title and Prefix introduced in WP5.5.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 *
	 * @param string $title Current archive title value.
	 * @param string $original_title Title without prefix.
	 * @param string $prefix Archive title prefix.
	 * @return string|void
	 */
	public static function kind_archive_title( $title, $original_title = null, $prefix = null ) {
		$return = array();

		/**
		 * This filter is documented in wp-includes/general-template.php
		 */
		$prefix = apply_filters( 'get_the_archive_title_prefix', $prefix );

		if ( is_tax() || is_category() || is_tag() ) {
			$terms = self::get_terms_from_query();
			foreach ( $terms as $term ) {
				if ( 'kind' === $term->taxonomy ) {
					$return[] = self::get_kind_info( $term->slug, 'name' );
				} else {
					$return[] = $term->name;
				}
			}
			if ( $return ) {
				$title = join( ', ', $return );
			}
			if ( is_year() ) {
				/* translators: 1: Taxonomy. Yearly archive title. 2: Year */
				$title = sprintf( __( '%1$1s - %2$2s', 'indieweb-post-kinds' ), $title, get_the_date( _x( 'Y', 'yearly archives date format', 'indieweb-post-kinds' ) ) );
			} elseif ( is_month() ) {
				/* translators: 1: Taxonomy. 2: Month name and year */
				$title = sprintf( __( '%1$1s - %2$2s', 'indieweb-post-kinds' ), $title, get_the_date( _x( 'F Y', 'monthly archives date format', 'indieweb-post-kinds' ) ) );
			} elseif ( is_day() ) {
				/* translators: 1. Taxonomy . 1: Date */
				$title = sprintf( __( '%1$1s - %2$2s', 'indieweb-post-kinds' ), $title, get_the_date( _x( 'F j, Y', 'daily archives date format', 'indieweb-post-kinds' ) ) );
			}
		} elseif ( get_query_var( 'kind_firehose' ) ) {
			/* translators: 1. Title 2. Translated term for Firehose Feed  */
			$title = sprintf( __( '%1$s - %2$2s', 'indieweb-post-kinds' ), $title, __( 'Firehose', 'indieweb-post-kinds' ) );
		}

		if ( $prefix ) {
				$title = sprintf(
					/* translators: 1: Title prefix. 2: Title. */
					_x( '%1$s %2$s', 'archive title', 'indieweb-post-kinds' ),
					$prefix,
					'<span>' . $title . '</span>'
				);
		}
		return $title;
	}

	/**
	 * Filters the post kind archive description.
	 *
	 * @since 2.5.2
	 *
	 * @access public
	 *
	 * @param string $title Current archive description.
	 * @return string
	 */
	public static function kind_archive_description( $title ) {
		$return = array();
		if ( is_tax( 'kind' ) ) {
			$terms = self::get_terms_from_query();
			foreach ( $terms as $term ) {
				if ( 'kind' === $term->taxonomy ) {
					$return[] = self::get_kind_info( $term->slug, 'description' );
				} else {
					$return[] = $term->name;
				}
			}
			if ( $return ) {
				return join( '<br />', $return );
			}
		}
		return $title;
	}

	/**
	 * Sets Post Format for Post Kind.
	 *
	 * @since 2.5.0
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 * @param bool    $update  Whether this is an existing post being updated.
	 */
	public static function post_formats( $post_id, $post, $update ) {
		$kind = get_post_kind_slug( $post_id );
		if ( ! $update ) {
			set_post_format( $post_id, self::get_kind_info( $kind, 'format' ) );
		}
	}

	/**
	 * Fiters the `<title>` tag parts for the post kind.
	 *
	 * @since 3.1.3
	 *
	 * @access public
	 *
	 * @param array $parts Document title parts.
	 * @return mixed
	 */
	public static function document_title_parts( $parts ) {
		if ( is_tax() || is_category() || is_tag() ) {
			$terms  = self::get_terms_from_query();
			$return = array();
			foreach ( $terms as $term ) {
				if ( 'kind' === $term->taxonomy ) {
					$return[] = self::get_kind_info( $term->slug, 'name' );
				} else {
					$return[] = $term->name;
				}
			}
			if ( $return ) {
				$parts['title'] = join( ', ', $return );
			}
		}
		return $parts;
	}

	/**
	 * Callback for the taxonomy meta box for our post kinds taxonomy.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function select_metabox( $post ) {
		$include = array_merge( Kind_Config::get_termslist(), array( 'note', 'reply', 'article' ) );
		/**
		 * Filters the kinds offered in the editor and listed by the Kind Menu widget.
		 *
		 * By default these are the kinds selected in the settings, plus note, reply and article.
		 *
		 * @since 2.0.2
		 *
		 * @param string[] $include Kind slugs.
		 */
		$include = array_unique( apply_filters( 'kind_include', $include ) );
		// Note cannot be removed or disabled without hacking the code.
		if ( ! in_array( 'note', $include, true ) ) {
			$include[] = 'note';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preselects the kind on the new post screen; nothing is saved.
		$requested = ( isset( $_GET['kind'] ) && is_string( $_GET['kind'] ) ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';
		if ( '' !== $requested ) {
			$default = get_term_by( 'slug', $requested, 'kind' );
		} elseif ( 'publish' === get_post_status( $post ) ) {
			// On existing published posts without a kind fall back on article which most closely mimics the behavior of an unclassified post.
			$default = get_term_by( 'slug', 'article', 'kind' );
		} else {
			$default = get_term_by( 'slug', get_option( 'kind_default' ), 'kind' );
		}

		$terms     = get_terms(
			array(
				'taxonomy'   => 'kind',
				'hide_empty' => 0,
			)
		);
		$postterms = get_the_terms( $post->ID, 'kind' );
		$current   = ( $postterms ? array_pop( $postterms ) : false );
		$current   = ( $current ? $current->term_id : $default->term_id );
		echo '<div id="kind-all">';
		echo '<ul id="taxonomy-kind" class="list:kind category-tabs form-no-clear">';
		foreach ( $terms as $term ) {
			$id   = 'kind-' . $term->term_id;
			$slug = $term->slug;
			if ( in_array( $slug, $include, true ) ) {
				printf( '<li id="%1$s" class="kind-%2$s"><label class="selectit">', esc_attr( $id ), esc_attr( $slug ) );
				printf( '<input type="radio" id="in-%1$s" name="tax_input[kind]" value="%2$s" %3$s />', esc_attr( $id ), esc_attr( $slug ), checked( $current, $term->term_id, false ) );
				self::get_icon( $slug, true );
				echo esc_html( self::get_kind_info( $slug, 'singular_name' ) );
				echo '<br />';
				echo '</label></li>';

			}
		}
		echo '</ul></div>';
	}

	/**
	 * Register our post kinds.
	 *
	 * @since 3.1.0
	 *
	 * @access public
	 *
	 * @param string $slug Post kind slug.
	 * @param array  $args {
	 *     Post kind arguments. Arguments that are not listed are kept and can
	 *     be read as properties of the Post_Kind.
	 *
	 *     @type string $singular_name   Name for one instance of the kind. Default the slug.
	 *     @type string $name            General name for the kind, plural. Default the slug.
	 *     @type string $verb            The verb or action, such as 'Liked'. Default the slug.
	 *     @type string $property        Microformats 2 property, such as 'like-of'. Default empty.
	 *     @type array  $properties      The fields for the kind, keyed by property. See Kind_Fields. A
	 *                                   'name' field means the kind has a title.
	 *     @type string $format          Post format that maps to this kind. Default 'standard'.
	 *     @type string $icon            Icon name. Default the slug.
	 *     @type string $description     Description of the kind.
	 *     @type string $description_url Link to more information.
	 *     @type string $shortlink       Shortlink code for the kind.
	 *     @type bool   $title           Deprecated since 4.0.2: add a name field to the properties
	 *                                   instead (Kind_Fields::title_field()). True adds one.
	 *     @type bool   $show            Whether to show the kind in Settings. Default false.
	 * }
	 * @return bool True if the kind was registered, false if it already exists.
	 */
	public static function register_post_kind( $slug, $args ) {
		$kind = new Post_Kind( $slug, $args );
		// Do not allow reregistering existing kinds.
		if ( isset( self::$kinds[ $slug ] ) ) {
			return false;
		}
		self::$kinds[ $slug ] = $kind;
		return true;
	}

	/**
	 * Retrieve info on a provided post kind.
	 *
	 * @since 3.1.0
	 *
	 * @access public
	 *
	 * @param string $slug Post kind to retrieve.
	 * @return bool|mixed
	 */
	public static function get_post_kind_info( $slug ) {
		if ( isset( self::$kinds[ $slug ] ) ) {
			return self::$kinds[ $slug ];
		}
		return false;
	}

	/**
	 * Enables a hidden post kind.
	 *
	 * @since 3.1.0
	 *
	 * @access public
	 *
	 * @param string $slug Post kind slug.
	 * @param bool   $show Whether or not to show the post kind.
	 * @return bool
	 */
	public static function set_post_kind_visibility( $slug, $show = true ) {
		if ( isset( self::$kinds[ $slug ] ) ) {
			self::$kinds[ $slug ]->show = ( $show ? true : false );
			return true;
		}
		return false;
	}

	/**
	 * Retrieve list of registered post kinds.
	 *
	 * @since 3.1.0
	 *
	 * @access public
	 * @return array
	 */
	public static function get_kind_list() {
		return array_keys( self::$kinds );
	}

	/**
	 * Returns all translated strings.
	 *
	 * @since 2.5.2
	 *
	 * @param string $kind     Post Kind to return.
	 * @param string $property The individual property.
	 * @return string|array Return kind-property. If either is set to all, return all.
	 */
	public static function get_kind_info( $kind, $property ) {
		if ( ! is_string( $kind ) || ! $property ) {
			return false;
		}
		if ( 'all' === $kind ) {
			return self::$kinds;
		}
		if ( ! array_key_exists( $kind, self::$kinds ) ) {
			return false;
		}
		$k = self::$kinds[ $kind ];
		if ( 'all' === $property ) {
			return $k;
		}
		if ( ! $k->has( $property ) ) {
			return false;
		}
		return $k->$property;
	}

	/**
	 * Add available webmention links.
	 *
	 * @since 2.3.5
	 *
	 * @access public
	 *
	 * @param array $links   Array of existing webmention links.
	 * @param int   $post_id Post ID.
	 * @return array
	 */
	public static function webmention_links( $links, $post_id ) {
		$kind_post = new Kind_Post( $post_id );
		$cites     = $kind_post->get_cite( 'url' );
		if ( is_string( $cites ) ) {
			$links[] = $cites;
		}
		if ( is_array( $cites ) ) {
			$links = array_merge( $links, $cites );
			$links = array_unique( $links );
		}
		return $links;
	}

	/**
	 * Add available enclosure links.
	 *
	 * @since 3.0.4
	 *
	 * @access public
	 *
	 * @param array $links   Array of existing enclosure links.
	 * @param int   $post_id Post ID.
	 * @return array
	 */
	public static function enclosure_links( $links, $post_id ) {
		$kind_post = new Kind_Post( $post_id );
		if ( in_array( $kind_post->get_kind(), array( 'photo', 'video', 'audio' ), true ) ) {
			$cites = $kind_post->get_cite( 'url' );
			if ( is_string( $cites ) ) {
				$links[] = $cites;
			}
			if ( is_array( $cites ) ) {
				$links = array_merge( $links, $cites );
				$links = array_unique( $links );
			}
		}
		return $links;
	}

	/**
	 * Generate a dropdown of our post kinds for the post list table view.
	 *
	 * @since 2.5.2
	 *
	 * @access public
	 * @param string $post_type Current post type being listed.
	 * @param string $which     Current part of the post list table being rendered.
	 */
	public static function kind_dropdown( $post_type, $which ) {
		if ( 'post' === $post_type ) {
			$taxonomy      = 'kind';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A list-table filter; nothing is saved.
			$selected      = ( isset( $_GET[ $taxonomy ] ) && is_string( $_GET[ $taxonomy ] ) ) ? sanitize_key( wp_unslash( $_GET[ $taxonomy ] ) ) : '';
			$kind_taxonomy = get_taxonomy( $taxonomy );
			wp_dropdown_categories(
				array(
					/* translators: All */
					'show_option_all' => sprintf( __( 'All %1s', 'indieweb-post-kinds' ), $kind_taxonomy->label ),
					'taxonomy'        => $taxonomy,
					'name'            => $taxonomy,
					'orderby'         => 'name',
					'selected'        => $selected,
					'hierarchical'    => false,
					'show_count'      => true,
					'hide_empty'      => true,
					'value_field'     => 'slug',
				)
			);
		}
	}

	/**
	 * Set our post kind terms upon publish transition status.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 *
	 * @param int          $post_id Current post ID.
	 * @param WP_Post|null $post    Current post object.
	 */
	public static function publish( $post_id, $post = null ) {
		if ( 'post' !== get_post_type( $post_id ) ) {
			return;
		}
		$terms = wp_get_post_terms( $post_id, 'kind' );
		if ( ! is_wp_error( $terms ) && empty( $terms ) ) {
			set_post_kind( $post_id, get_option( 'kind_default' ) );
		}
	}

	/**
	 * Maybe set our post kind terms upon post status transition.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 *
	 * @param string  $new  New post status.
	 * @param string  $old  Old post status.
	 * @param WP_Post $post Post object.
	 */
	public static function transition( $new, $old, $post ) {
		if ( 'publish' === $new ) {
			self::publish( $post->ID, $post );
		}
	}

	/**
	 * Filter the classes on a post's markup.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 *
	 * @param array $classes Current post classes.
	 * @return array
	 */
	public static function post_class( $classes ) {
		if ( 'post' !== get_post_type() ) {
			return $classes;
		}
		$classes[] = 'kind-' . get_post_kind_slug();
		return $classes;
	}

	/**
	 * Returns a pretty, translated version of a post kind slug.
	 *
	 * @since 2.1.1
	 *
	 * @param string $slug A post format slug.
	 * @return string The translated post format name.
	 */
	public static function get_post_kind_string( $slug ) {
		$string = self::get_kind_info( $slug, 'singular_name' );
		return $string ? $string : '';
	}

	/**
	 * Returns a link to a post kind index.
	 *
	 * @since 2.1.1
	 *
	 * @param string $kind The post kind slug.
	 * @return string The post kind term link.
	 */
	public static function get_post_kind_link( $kind ) {
		$term = get_term_by( 'slug', $kind, 'kind' );
		if ( ! $term || is_wp_error( $term ) ) {
			return false;
		}
		return get_term_link( $term );
	}

	/**
	 * Retrieve a total count statistic for a given post kind.
	 *
	 * @since 3.1.3
	 *
	 * @access public
	 *
	 * @param string $kind Post kind to get post count for.
	 * @return bool|int
	 */
	public static function get_post_kind_count( $kind ) {
		$term = get_term_by( 'slug', $kind, 'kind' );
		if ( ! $term || is_wp_error( $term ) ) {
			return false;
		}
		return $term->count;
	}

	/**
	 * Returns the post kind slug for the current post.
	 *
	 * @since 2.1.1
	 *
	 * @access public
	 *
	 * @param WP_Post|int|null $post Post to retrieve post kind slug for.
	 * @return bool|string
	 */
	public static function get_post_kind_slug( $post = null ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false; }
		$_kind = get_the_terms( $post, 'kind' );
		if ( ! empty( $_kind ) ) {
			$kind = array_shift( $_kind );
			return $kind->slug;
		} else {
			return false; }
	}

	/**
	 * Returns the post kind name for the current post.
	 *
	 * @since 2.1.1
	 *
	 * @access public
	 *
	 * @param WP_Post|int|null $post Optional. Post ID or post object. Default the current post.
	 * @return string|false The kind's translated name, or false if the post has no kind.
	 */
	public static function get_post_kind( $post = null ) {
		$kind = get_post_kind_slug( $post );
		if ( $kind ) {
			return self::get_kind_info( $kind, 'singular_name' );
		} else {
			return false;
		}
	}


	/**
	 * Check if a post has any of the given kinds, or any kind.
	 *
	 * @since 2.1.1
	 *
	 * @uses has_term()
	 *
	 * @param string|array $kinds Optional. The kind to check.
	 * @param object|int   $post Optional. The post to check. If not supplied, defaults to the current post if used in the loop.
	 * @return bool True if the post has any of the given kinds (or any kind, if no kind specified), false otherwise.
	 */
	public static function has_post_kind( $kinds = array(), $post = null ) {
		$kind = array();
		if ( $kinds ) {
			foreach ( (array) $kinds as $single ) {
				$kind[] = sanitize_key( $single );
			}
		}
		return has_term( $kind, 'kind', $post );
	}

	/**
	 * Assign a kind to a post.
	 *
	 * @since 2.1.1
	 *
	 * @param int|WP_Post $post The post for which to assign a kind.
	 * @param string      $kind Optional. A registered kind's slug. Default 'article'.
	 * @return array|false|WP_Error Array of affected term IDs on success. WP_Error if the post
	 *                              or the kind is not valid, or false on failure.
	 */
	public static function set_post_kind( $post, $kind = 'article' ) {
		$post = get_post( $post );
		if ( empty( $post ) ) {
			return new WP_Error( 'invalid_post', __( 'Invalid post', 'indieweb-post-kinds' ) ); }
		$kind = sanitize_key( $kind );
		if ( ! self::get_kind_info( $kind, 'all' ) ) {
			return new WP_Error( 'invalid_kind', __( 'Invalid Kind', 'indieweb-post-kinds' ) );
		}
		return wp_set_post_terms( $post->ID, $kind, 'kind' );
	}

	/**
	 * Update callback for the kind REST field.
	 *
	 * @since 3.1.0
	 *
	 * @access public
	 *
	 * @param string        $kind Post kind to set.
	 * @param WP_Post|array $post Post being updated.
	 * @return true|WP_Error True on success, WP_Error if the kind could not be set.
	 */
	public static function set_rest_post_kind( $kind, $post ) {
		// WordPress passes the post being updated as a WP_Post object.
		$post_id = $post instanceof WP_Post ? $post->ID : ( is_array( $post ) && isset( $post['id'] ) ? (int) $post['id'] : 0 );
		if ( ! $post_id ) {
			return new WP_Error( 'rest_invalid_post', __( 'Invalid post.', 'indieweb-post-kinds' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'rest_cannot_edit', __( 'Sorry, you are not allowed to set the kind of this post.', 'indieweb-post-kinds' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$result = self::set_post_kind( $post_id, $kind );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}
		return true;
	}

	/**
	 * Get callback for the kind REST field.
	 *
	 * @since 4.0.0
	 *
	 * @access public
	 *
	 * @param array $post Prepared post data, as an array with an id key.
	 * @return string|false The post's kind slug, or false if it has none.
	 */
	public static function get_rest_post_kind( $post ) {
		// The prepared post is an array; passing it to get_post() would cast it to 1.
		$post_id = is_array( $post ) && isset( $post['id'] ) ? (int) $post['id'] : 0;
		return $post_id ? self::get_post_kind_slug( $post_id ) : false;
	}

	/**
	 * Whether or not to display the before kind content.
	 *
	 * @since 2.6.6
	 *
	 * @access public
	 * @return mixed|void
	 */
	public static function before_kind() {
		/**
		 * Filters whether to show the kind's icon or name before the response.
		 *
		 * Return false to hide it everywhere and remove the display option from the settings page.
		 *
		 * @since 2.6.6
		 *
		 * @param bool $display Whether to show it. Default true.
		 */
		return apply_filters( 'kind_icon_display', true );
	}

	/**
	 * Display before Kind - either icon text or no display.
	 *
	 * @since 2.6.6
	 *
	 * @param string $kind    The slug for the kind of the current post.
	 * @param string $display Override display.
	 * @return string Marked up kind information.
	 */
	public static function get_before_kind( $kind, $display = null ) {
		if ( ! self::before_kind() ) {
			return '';
		}
		if ( ! $display ) {
			$display = get_option( 'kind_display' );
		}
		$text = '<span class="kind-display-text">' . esc_html( self::get_kind_info( $kind, 'verb' ) ) . '</span> ';
		$icon = self::get_icon( $kind );
		/**
		 * Filters whether the kind's icon can be shown before the response.
		 *
		 * Where it can't, the icon is left out and the "icon" display shows the kind's name instead.
		 * Return false for output that can't show SVG, such as email.
		 *
		 * @since 4.0.1
		 *
		 * @param bool   $show_icon Whether the icon can be shown. Default true, except in feeds.
		 * @param string $kind      The slug for the kind.
		 */
		if ( 'text' !== $display && ! apply_filters( 'kind_display_icons', ! is_feed(), $kind ) ) {
			$icon = '';
			if ( 'icon' === $display ) {
				$display = 'text';
			}
		}
		switch ( $display ) {
			case 'both':
				return $icon . $text;
			case 'icon':
				return $icon;
			case 'text':
				return $text;
			default:
				return '';
		}
	}

	/**
	 * Retrieve the icon SVG for a provided post kind.
	 *
	 * @since 2.4.0
	 *
	 * @access public
	 *
	 * @param string $kind Post kind to retrieve the icon for.
	 * @param bool   $echo Whether or not the icon should be echo'd.
	 * @return string
	 */
	public static function get_icon( $kind, $echo = false ) {
		// Icons are shown per post, per widget item and per settings row; read each file once.
		static $svgs = array();
		$kind        = sanitize_key( $kind );
		if ( ! isset( $svgs[ $kind ] ) ) {
			$svg           = sprintf( '%1$ssvgs/%2$s.svg', plugin_dir_path( __DIR__ ), $kind );
			$svgs[ $kind ] = file_exists( $svg ) ? (string) file_get_contents( $svg ) : '';
			// A default size for places without the plugin's stylesheet, such as feed readers. CSS overrides it.
			$svgs[ $kind ] = preg_replace( '/^<svg\b/', '<svg width="1em" height="1em"', $svgs[ $kind ] );
		}
		if ( '' === $svgs[ $kind ] ) {
			return '';
		}
		$name       = self::get_kind_info( $kind, 'singular_name' );
		/**
		 * Filters the HTML attributes added to the span that wraps a kind icon.
		 *
		 * The string is output as-is, so it must be safe, escaped markup.
		 *
		 * @since 3.5.8
		 * @since 4.0.0 The default is empty; the stylesheet sizes the icon.
		 *
		 * @param string $attributes HTML attributes. Default empty.
		 */
		$attributes = (string) apply_filters( 'post_kinds_icon_attributes', '' );
		$attributes = '' === $attributes ? '' : ' ' . $attributes;
		$return     = sprintf( '<span class="svg-icon svg-%1$s" aria-label="%2$s" title="%2$s"%3$s><span aria-hidden="true">%4$s</span></span>', esc_attr( $kind ), esc_attr( $name ), $attributes, $svgs[ $kind ] );
		if ( $echo ) {
			echo $return; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The plugin's own SVG icon; the kind and name are escaped, and the attributes come from the post_kinds_icon_attributes filter.
		}
		return $return;
	}
} // End Class Kind_Taxonomy
