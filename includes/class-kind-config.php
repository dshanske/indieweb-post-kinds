<?php
/**
 * Kind_Config class.
 *
 * @package Post_Kinds
 * @since   2.0.2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the plugin settings and builds the settings page.
 *
 * @since 2.0.2
 */
class Kind_Config {

	/**
	 * Function to Initialize the Configuration.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 */
	public static function init() {
		add_action( 'admin_init', array( static::class, 'admin_init' ) );
		add_action( 'admin_menu', array( static::class, 'admin_menu' ), 11 );
		// Add post help tab.
		add_action( 'load-post.php', array( static::class, 'add_post_help_tab' ), 20 );
		add_action( 'load-options-permalink.php', array( static::class, 'save_kind_base' ) );

		$args = array(
			'type'              => 'array',
			'description'       => 'Kinds Enabled on This Site',
			'show_in_rest'      => false,
			'default'           => array( 'article', 'reply', 'bookmark' ),
			'sanitize_callback' => array( static::class, 'sanitize_kind_list' ),
		);
		register_setting( 'iwt_options', 'kind_termslist', $args );
		$args = array(
			'type'              => 'string',
			'description'       => 'Default Kind',
			'show_in_rest'      => false,
			'default'           => 'note',
			'sanitize_callback' => array( static::class, 'sanitize_default_kind' ),
		);
		register_setting( 'iwt_options', 'kind_default', $args );
		$args = array(
			'type'              => 'boolean',
			'description'       => 'Rich Embed Support for Whitelisted Sites',
			'show_in_rest'      => false,
			'default'           => 1,
			'sanitize_callback' => array( static::class, 'sanitize_checkbox' ),
		);
		register_setting( 'iwt_options', 'kind_embeds', $args );
		$args = array(
			'type'              => 'array',
			'description'       => 'Kinds Showing in Main Archive',
			'show_in_rest'      => false,
			'default'           => array(),
			'sanitize_callback' => array( static::class, 'sanitize_main_feed' ),
		);
		register_setting( 'iwt_options', 'kind_firehose', $args );
		$args = array(
			'type'              => 'array',
			'description'       => 'Kinds Hidden from Search Engines',
			'show_in_rest'      => false,
			'default'           => array(),
			'sanitize_callback' => array( static::class, 'sanitize_kind_list' ),
		);
		register_setting( 'iwt_options', 'kind_noindex', $args );

		$args = array(
			'type'              => 'boolean',
			'description'       => 'Response Information Should Be After Content',
			'show_in_rest'      => false,
			'default'           => 0,
			'sanitize_callback' => array( static::class, 'sanitize_checkbox' ),
		);
		register_setting( 'iwt_options', 'kind_bottom', $args );
		$args = array(
			'type'              => 'string',
			'description'       => 'Display Preferences for Before Kind',
			'show_in_rest'      => false,
			'default'           => 'icon',
			'sanitize_callback' => array( static::class, 'sanitize_display' ),
		);
		register_setting( 'iwt_options', 'kind_display', $args );
		$args = array(
			'type'              => 'string',
			'description'       => 'KSES Content Protection on Responses',
			'show_in_rest'      => false,
			'default'           => str_replace( '},"', "},\r\n\"", wp_json_encode( wp_kses_allowed_html( 'post' ), 128 ) ),
			'sanitize_callback' => array( static::class, 'sanitize_kses' ),
		);
		register_setting( 'iwt_options', 'kind_kses', $args );
		$args = array(
			'type'              => 'boolean',
			'description'       => 'Automatically add the Kind to the Title',
			'show_in_rest'      => false,
			'default'           => 0,
			'sanitize_callback' => array( static::class, 'sanitize_checkbox' ),
		);
		register_setting( 'iwt_options', 'kind_title', $args );
		$args = array(
			'type'              => 'string',
			'description'       => 'Kind Base',
			'show_in_rest'      => false,
			'default'           => '',
			'sanitize_callback' => array( static::class, 'sanitize_kind_base' ),
		);
		register_setting( 'permalink', 'kind_base', $args );
	}

	/**
	 * Sanitizes the kind_base setting.
	 *
	 * @since 4.0.0
	 *
	 * @param mixed $value Submitted value.
	 * @return string The base, such as 'type' or 'blog/type', or an empty string for the default.
	 */
	public static function sanitize_kind_base( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$segments = array_filter( array_map( 'sanitize_title', explode( '/', $value ) ) );
		$base     = implode( '/', $segments );
		return 'kind' === $base ? '' : $base;
	}

	/**
	 * Saves the Kind base field on Settings > Permalinks.
	 *
	 * Core's permalink page doesn't save fields that plugins add, so this runs
	 * before it, with its nonce. Core flushes the rewrite rules when the page
	 * reloads.
	 *
	 * @since 4.0.0
	 */
	public static function save_kind_base() {
		if ( ! isset( $_POST['kind_base'] ) || ! is_string( $_POST['kind_base'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'update-permalink' );
		// Sanitized by sanitize_kind_base(), the setting's sanitize callback.
		update_option( 'kind_base', wp_unslash( $_POST['kind_base'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	/**
	 * Outputs the Kind base field on Settings > Permalinks.
	 *
	 * @since 4.0.0
	 */
	public static function kind_base_callback() {
		printf(
			'<input name="kind_base" id="kind_base" type="text" value="%1$s" class="regular-text code" placeholder="kind" />',
			esc_attr( get_option( 'kind_base', '' ) )
		);
	}

	/**
	 * Sanitizes a list of kinds: the kind_termslist and kind_noindex settings.
	 *
	 * @since 4.0.0
	 *
	 * @param mixed $value Submitted value.
	 * @return string[] Registered kind slugs.
	 */
	public static function sanitize_kind_list( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$value = array_map( 'sanitize_key', array_filter( $value, 'is_string' ) );
		return array_values( array_unique( array_intersect( $value, Kind_Taxonomy::get_kind_list() ) ) );
	}

	/**
	 * Sanitizes the kind_firehose setting: the kinds shown in the main feed.
	 *
	 * An empty list means every kind is shown. A list of every kind in the
	 * settings is saved that way too, so the main query isn't filtered for nothing.
	 *
	 * @since 4.0.3
	 *
	 * @param mixed $value Submitted value.
	 * @return string[] Registered kind slugs, or an empty array for every kind.
	 */
	public static function sanitize_main_feed( $value ) {
		$value = self::sanitize_kind_list( $value );
		return array_diff( self::get_settings_kinds(), $value ) ? $value : array();
	}

	/**
	 * Returns the kinds listed in the settings: note, and every kind registered to be shown there.
	 *
	 * @since 4.0.3
	 *
	 * @return string[] Kind slugs.
	 */
	private static function get_settings_kinds() {
		$kinds = array();
		foreach ( Kind_Taxonomy::get_kind_list() as $kind ) {
			if ( 'note' === $kind || Kind_Taxonomy::get_post_kind_info( $kind )->show ) {
				$kinds[] = $kind;
			}
		}
		return $kinds;
	}

	/**
	 * Sanitizes the default kind setting.
	 *
	 * @since 4.0.0
	 *
	 * @param mixed $value Submitted value.
	 * @return string A registered kind slug, or note.
	 */
	public static function sanitize_default_kind( $value ) {
		$value = is_string( $value ) ? sanitize_key( $value ) : '';
		return in_array( $value, Kind_Taxonomy::get_kind_list(), true ) ? $value : 'note';
	}

	/**
	 * Sanitizes the display setting for the text before a kind.
	 *
	 * @since 4.0.0
	 *
	 * @param mixed $value Submitted value.
	 * @return string icon, text, both or hide. Defaults to icon.
	 */
	public static function sanitize_display( $value ) {
		return in_array( $value, array( 'icon', 'text', 'both', 'hide' ), true ) ? $value : 'icon';
	}

	/**
	 * Sanitizes a checkbox setting.
	 *
	 * @since 4.0.0
	 *
	 * @param mixed $value Submitted value.
	 * @return int 1 if checked, otherwise 0.
	 */
	public static function sanitize_checkbox( $value ) {
		return empty( $value ) ? 0 : 1;
	}

	/**
	 * Sanitizes the allowed HTML setting, a JSON object as wp_kses() expects.
	 *
	 * Invalid JSON is rejected and the previous value kept.
	 *
	 * @since 4.0.0
	 *
	 * @param mixed $value Submitted value.
	 * @return string JSON-encoded allowed HTML.
	 */
	public static function sanitize_kses( $value ) {
		$decoded = is_string( $value ) ? json_decode( $value, true ) : null;
		if ( is_array( $decoded ) ) {
			return $value;
		}
		// The settings error API is only loaded in the admin.
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'kind_kses', 'kind_kses_invalid', __( 'The allowed HTML must be a valid JSON object. The previous value has been kept.', 'indieweb-post-kinds' ) );
		}
		$previous = get_option( 'kind_kses' );
		return is_string( $previous ) ? $previous : '';
	}

	/**
	 * Returns the kinds enabled in settings (the kind_termslist option).
	 *
	 * Always returns an array of registered kind slugs, whatever is stored: the
	 * option can be missing, false or hold kinds that are no longer registered.
	 * Note, which is always available, is not included unless it was saved.
	 *
	 * @since 4.0.0
	 *
	 * @return string[] Kind slugs.
	 */
	public static function get_termslist() {
		$termslist = get_option( 'kind_termslist' );
		if ( ! is_array( $termslist ) ) {
			return array();
		}
		return array_values( array_intersect( $termslist, Kind_Taxonomy::get_kind_list() ) );
	}

	/**
	 * Function to Set up Settings.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 */
	public static function admin_init() {
		add_action( 'admin_bar_menu', array( static::class, 'dashbar_links' ), 20 );
		add_action( 'admin_bar_menu', array( static::class, 'remove_dashbar_post' ), 200 );
		add_settings_field(
			'kind_base',
			__( 'Kind base', 'indieweb-post-kinds' ),
			array( static::class, 'kind_base_callback' ),
			'permalink',
			'optional',
			array( 'label_for' => 'kind_base' )
		);
		add_settings_section(
			'iwt-kinds',
			__( 'Kinds', 'indieweb-post-kinds' ),
			array( static::class, 'kinds_callback' ),
			'iwt_options'
		);
		add_settings_section(
			'iwt-content',
			__(
				'Content Options',
				'indieweb-post-kinds'
			),
			array( static::class, 'options_callback' ),
			'iwt_options'
		);
		add_settings_field(
			'defaultkind',
			__( 'Default Kind for New Posts', 'indieweb-post-kinds' ),
			array( static::class, 'defaultkind_callback' ),
			'iwt_options',
			'iwt-content'
		);

		add_settings_field(
			'embeds',
			__( 'Embed Sites into your Response', 'indieweb-post-kinds' ),
			array( static::class, 'checkbox_callback' ),
			'iwt_options',
			'iwt-content',
			array(
				'name' => 'kind_embeds',
			)
		);

		add_settings_field(
			'bottom',
			__( 'Move Response to Bottom of Content', 'indieweb-post-kinds' ),
			array( static::class, 'checkbox_callback' ),
			'iwt_options',
			'iwt-content',
			array(
				'name' => 'kind_bottom',
			)
		);

		add_settings_field(
			'display',
			__( 'Display Before Kind', 'indieweb-post-kinds' ),
			array( static::class, 'radio_callback' ),
			'iwt_options',
			'iwt-content',
			array(
				'name'    => 'kind_display',
				'class'   => Kind_Taxonomy::before_kind() ? '' : 'hidden',
				'options' => array(
					'icon' => __( 'Show Icon', 'indieweb-post-kinds' ),
					'text' => __( 'Show Text', 'indieweb-post-kinds' ),
					'both' => __( 'Show Icon and Text', 'indieweb-post-kinds' ),
					'hide' => __( 'Display Nothing', 'indieweb-post-kinds' ),
				),
			)
		);

		if ( POST_KINDS_KSES ) {
			add_settings_field(
				'contentelements',
				__( 'Response Content Allowed Html Elements', 'indieweb-post-kinds' ) . ' <a href="http://codex.wordpress.org/Function_Reference/wp_kses">*</a>',
				array( static::class, 'textbox_callback' ),
				'iwt_options',
				'iwt-content',
				array(
					'name' => 'kind_kses',
				)
			);
		}
		add_settings_field(
			'title',
			__( 'Automatically add the Kind to the Title', 'indieweb-post-kinds' ),
			array( static::class, 'checkbox_callback' ),
			'iwt_options',
			'iwt-content',
			array(
				'name' => 'kind_title',
			)
		);
		// Add Query Var to Admin.
		add_filter( 'query_vars', array( static::class, 'query_var' ) );
	}

	/**
	 * Function to add our kindurl query var.
	 *
	 * @since 2.3.3
	 *
	 * @access public
	 *
	 * @param array $vars Current array of query variables.
	 * @return array
	 */
	public static function query_var( $vars ) {
		$vars[] = 'kindurl';
		return $vars;
	}

	/**
	 * Function to remove "post" from the "New" admin bar section.
	 *
	 * @since 3.0.7
	 *
	 * @access public
	 *
	 * @param WP_Admin_Bar $wp_admin_bar The admin bar.
	 */
	public static function remove_dashbar_post( $wp_admin_bar ) {
		$wp_admin_bar->remove_menu( 'new-post' );
	}

	/**
	 * Function to add our Post Kind post links to the "New" admin bar section.
	 *
	 * @since 3.0.7
	 *
	 * @access public
	 *
	 * @param WP_Admin_Bar $wp_admin_bar The admin bar.
	 */
	public static function dashbar_links( $wp_admin_bar ) {
		$termslist = self::get_termslist();
		// Note can never be removed.
		array_unshift( $termslist, 'note' );
		foreach ( array_unique( $termslist ) as $term ) {
			$wp_admin_bar->add_menu(
				array(
					'parent' => 'new-content',
					'id'     => $term,
					'title'  => Kind_Taxonomy::get_kind_info( $term, 'singular_name' ),
					'href'   => add_query_arg( 'kind', $term, admin_url( 'post-new.php' ) ),
				)
			);
		}
	}

	/**
	 * Adds Options Page for Plugin Options.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 */
	public static function admin_menu() {
		// If the IndieWeb Plugin is installed use its menu.
		if ( class_exists( 'IndieWeb_Plugin' ) ) {
			add_submenu_page(
				'indieweb',
				__( 'Post Kinds', 'indieweb-post-kinds' ), // page title.
				__( 'Post Kinds', 'indieweb-post-kinds' ), // menu title.
				'manage_options', // access capability.
				'kind_options',
				array( static::class, 'options_form' )
			);
		} else {
			add_options_page( '', __( 'Post Kinds', 'indieweb-post-kinds' ), 'manage_options', 'kind_options', array( static::class, 'options_form' ) );
		}
	}

	/**
	 * Callback for Options on Options Page.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 */
	public static function options_callback() {
	}

	/**
	 * Outputs the per-kind settings: whether each kind is enabled, in the main feed and open to search engines.
	 *
	 * @since 4.0.3
	 */
	public static function kinds_callback() {
		$kinds    = self::get_settings_kinds();
		$enabled  = self::get_termslist();
		$main     = self::sanitize_kind_list( get_option( 'kind_firehose' ) );
		$hidden   = self::sanitize_kind_list( get_option( 'kind_noindex' ) );
		$show_all = empty( $main );
		$columns  = array(
			'enabled' => __( 'Enabled', 'indieweb-post-kinds' ),
			'main'    => __( 'Main feed', 'indieweb-post-kinds' ),
			'search'  => __( 'Search engines', 'indieweb-post-kinds' ),
		);
		?>
		<p><?php esc_html_e( 'Choose which kinds you use, and where posts of each kind can be found.', 'indieweb-post-kinds' ); ?></p>
		<ul class="ul-disc">
			<li><strong><?php echo esc_html( $columns['enabled'] ); ?></strong>: <?php esc_html_e( 'You can choose this kind when you write a post. Turning a kind off does not change posts you have already published. Note is always enabled, and the editor always offers Article and Reply.', 'indieweb-post-kinds' ); ?></li>
			<li><strong><?php echo esc_html( $columns['main'] ); ?></strong>: <?php esc_html_e( 'Posts appear on your home page, in your main RSS and Atom feeds, and in results from your site\'s own search box. Posts of other kinds keep their own pages, and are still in their kind\'s archive and in the firehose feed, which has every kind. If no kind is ticked, every kind is shown.', 'indieweb-post-kinds' ); ?></li>
			<li><strong><?php echo esc_html( $columns['search'] ); ?></strong>: <?php esc_html_e( 'Google, Bing and other search engines may list each post\'s own page. Untick a kind to ask them not to, and to leave its posts out of the WordPress sitemap. Visitors to your site and feed readers see no difference. You might do this for kinds that mostly point to other sites, such as bookmarks, so that people searching find the original page. If an SEO plugin makes your sitemap, exclude the posts there too.', 'indieweb-post-kinds' ); ?></li>
		</ul>
		<?php
		// Keep stored choices for kinds that have no row.
		foreach ( array(
			'kind_termslist' => $enabled,
			'kind_firehose'  => $main,
			'kind_noindex'   => $hidden,
		) as $name => $stored ) {
			foreach ( $stored as $kind ) {
				if ( ! in_array( $kind, $kinds, true ) || ( 'note' === $kind && 'kind_termslist' === $name ) ) {
					printf( '<input type="hidden" name="%1$s[]" value="%2$s" />', esc_attr( $name ), esc_attr( $kind ) );
				}
			}
		}
		?>
		<table class="widefat striped" id="kind-settings">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Kind', 'indieweb-post-kinds' ); ?></th>
					<?php
					foreach ( $columns as $column ) {
						printf( '<th scope="col">%s</th>', esc_html( $column ) );
					}
					?>
				</tr>
			</thead>
			<tbody>
			<?php
			foreach ( $kinds as $kind ) {
				$info = Kind_Taxonomy::get_post_kind_info( $kind );
				$name = $info->singular_name;
				echo '<tr>';
				printf( '<th scope="row">%1$s<strong>%2$s</strong><br />%3$s</th>', Kind_Taxonomy::get_icon( $kind ), esc_html( $name ), esc_html( $info->description ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The plugin's own SVG icon markup.
				if ( 'note' === $kind ) {
					printf( '<td><input type="checkbox" checked="checked" disabled="disabled" aria-label="%s" /></td>', esc_attr( $name . ': ' . $columns['enabled'] ) );
				} else {
					printf( '<td><input type="checkbox" name="kind_termslist[]" value="%1$s" aria-label="%2$s" %3$s /></td>', esc_attr( $kind ), esc_attr( $name . ': ' . $columns['enabled'] ), checked( in_array( $kind, $enabled, true ), true, false ) );
				}
				printf( '<td><input type="checkbox" name="kind_firehose[]" value="%1$s" aria-label="%2$s" %3$s /></td>', esc_attr( $kind ), esc_attr( $name . ': ' . $columns['main'] ), checked( $show_all || in_array( $kind, $main, true ), true, false ) );
				// The option lists hidden kinds: the hidden input submits the kind, and a ticked box replaces it with 0, which is dropped on save.
				printf( '<td><input type="hidden" name="kind_noindex[%1$s]" value="%1$s" /><input type="checkbox" name="kind_noindex[%1$s]" value="0" aria-label="%2$s" %3$s /></td>', esc_attr( $kind ), esc_attr( $name . ': ' . $columns['search'] ), checked( in_array( $kind, $hidden, true ), false, false ) );
				echo '</tr>';
			}
			?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Generate a Checkbox.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 * @param array $args {
	 *      Arguments.
	 *
	 *      @type string $name Checkbox Name.
	 */
	public static function checkbox_callback( array $args ) {
		$option  = get_option( $args['name'] );
		$checked = intval( $option ?? 0 );
		printf( '<input name="%1$s" type="hidden" value="0" />', esc_attr( $args['name'] ) );
		printf( '<input name="%1$s" type="checkbox" value="1" %2$s />', esc_attr( $args['name'] ), checked( 1, $checked, false ) );
	}

	/**
	 * Generate a Textbox.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 * @param array $args {
	 *    Arguments.
	 *
	 *    @type string $name Textbox Name.
	 */
	public static function textbox_callback( array $args ) {
		$option = get_option( $args['name'] );
		if ( is_array( $option ) ) {
			$option = wp_json_encode( $option, JSON_PRETTY_PRINT );
		}
		echo "<textarea rows='10' cols='50' class='large-text code' name='" . esc_attr( $args['name'] ) . "'>" . esc_textarea( (string) $option ) . '</textarea> ';
	}

	/**
	 * Generate a Term List.
	 *
	 * @since 2.5.0
	 * @deprecated 4.0.3 The settings page uses Kind_Config::kinds_callback().
	 *
	 * @access public
	 */
	public static function termcheck_callback() {
		$terms = Kind_Taxonomy::get_kind_list();
		// Hide these terms until ready for use for now.
		$termslist = self::get_termslist();
		echo '<div id="kind-all">';
		foreach ( $terms as $term ) {
			$value = Kind_Taxonomy::get_post_kind_info( $term );
			if ( $value->show ) {
				printf( '<input name="kind_termslist[]" type="checkbox" value="%1$s" %2$s />', esc_attr( $term ), checked( in_array( $term, $termslist, true ), true, false ) );
				printf( '%1$s<strong>%2$s</strong> - %3$s<br />', Kind_Taxonomy::get_icon( $term ), esc_html( $value->singular_name ), esc_html( $value->description ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The plugin's own SVG icon markup.
			}
		}
		echo '</div>';
	}

	/**
	 * Outputs a multiple select of kinds for a setting.
	 *
	 * @since 3.6.0
	 * @deprecated 4.0.3 The settings page uses Kind_Config::kinds_callback().
	 *
	 * @access public
	 *
	 * @param array $args Field arguments. 'name' is the option name.
	 */
	public static function kindmultiselect_callback( array $args ) {
		$terms   = self::get_termslist();
		$terms[] = 'note';
		$terms   = array_unique( $terms );

		$kindlist = get_option( $args['name'] );
		if ( ! is_array( $kindlist ) ) {
			$kindlist = array();
		}

		printf( '<select class="widefat" name="%1$s[]" id="%1$s" multiple>', esc_attr( $args['name'] ) );

		foreach ( $terms as $term ) {
			$value = Kind_Taxonomy::get_post_kind_info( $term );
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $term ), selected( in_array( $term, $kindlist, true ), true, false ), esc_html( $value->singular_name ) );
		}
		echo '</select>';
	}



	/**
	 * Generate a Kind Select List.
	 *
	 * @since 2.3.3
	 *
	 * @access public
	 */
	public static function defaultkind_callback() {
		$terms   = self::get_termslist();
		$terms[] = 'note';
		$terms   = array_unique( $terms );
		sort( $terms, SORT_STRING );

		$defaultkind = get_option( 'kind_default' );
		echo '<select name="kind_default" id="kind_default">';

		foreach ( $terms as $term ) {
			$value = Kind_Taxonomy::get_post_kind_info( $term );
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $term ), selected( $term, $defaultkind, false ), esc_html( $value->singular_name ) );
		}
		echo '</select>';
	}

	/**
	 * Generate Radio Options.
	 *
	 * @since 2.6.6
	 *
	 * @access public
	 *
	 * @param array $args array of radio option field args.
	 */
	public static function radio_callback( array $args ) {
		$display = get_option( 'kind_display' );
		foreach ( $args['options'] as $key => $value ) {
			printf( '<input id="%1$s" name="%1$s" type="radio" value="%2$s" class="%3$s" %4$s />%5$s<br />', esc_attr( $args['name'] ), esc_attr( $key ), esc_attr( $args['class'] ), checked( $key, $display, false ), esc_html( $value ) );
		}
	}

	/**
	 * Generate Options Form.
	 *
	 * @since 2.0.2
	 *
	 * @access public
	 */
	public static function options_form() {
		Kind_Taxonomy::kind_defaultterms();
		?>
		<div class="wrap">
			<h2> <?php esc_html_e( 'Indieweb Post Kinds', 'indieweb-post-kinds' ); ?> </h2>
			<p> <?php esc_html_e( 'Adds support for responding and interacting with other sites.', 'indieweb-post-kinds' ); ?>
			</p>
			<hr />
			<form method="post" action="options.php">
			<?php
			settings_fields( 'iwt_options' );
			do_settings_sections( 'iwt_options' );
			submit_button();
			?>
			</form>
		</div>
		<?php
	}

	/**
	 * Function to generate a help tab in the WordPress admin help tab.
	 *
	 * @since 2.3.0
	 *
	 * @access public
	 */
	public static function add_post_help_tab() {
		get_current_screen()->add_help_tab(
			array(
				'id'      => 'post_kind_help',
				'title'   => __( 'Post Properties', 'indieweb-post-kinds' ),
				'content' => __(
					'
 							<p> The Post Properties tab represents the Microformats properties of a Post. For different kinds of posts, the different
 							fields mean something different. Example: Artist Name vs Author Name</p>
 							<ul><strong>Main</strong>
 								<li><strong>URL</strong> - The URL the post is responding to</li>
 								<li><strong>Name/Title</strong> - The name of what is being responded to</li>
 								<li><strong>Summary/Quote</strong> - Summary of what the post is responding to or quote</li>
 								<li><strong>Tags</strong> - Tags or categories for the piece to be displayed as hashtags</li>
 							</ul>
 							<ul><strong>Details</strong>
 								<li><strong>Site Name/Publication/Album</strong></li>
 								<li><strong>Featured Image/Site Icon</strong> - The URL of a featured image of what is being responded to or a site icon</li>
 			              				<li><strong>Published Time</strong></li>
 			              				<li><strong>Updated Time</strong></li>
 							</ul>
 							<ul><strong>Author</strong>
 								<li><strong>Author/Artist Name</strong> </li>
 								<li><strong>Author/Artist URL</strong></li>
 								<li><strong>Author/Artist Photo URL</strong></li>
 							</ul>
 							<ul><strong>Other</strong>
 			              				<li><strong>Start Time</strong></li>
 			              				<li><strong>End Time</strong></li>
 								<li><strong>Duration</strong> - Duration is calculated based on the difference between start and end time. You may just use the time field,
 								omitting date and timezone and setting start time to 0:00:00 to set a simple duration.</li>
 								<li><strong>RSVP</strong> - For RSVP posts, you can specify whether you are attending, not attending, unsure, or simply interested.</li>
 			            			</ul>
 						',
					'indieweb-post-kinds'
				),
			)
		);
	}
} // End Class
