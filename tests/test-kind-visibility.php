<?php

/**
 * The per-kind settings table, and keeping kinds out of search engines.
 */
class KindVisibilityTest extends WP_UnitTestCase {
	public function tear_down() {
		unset( $GLOBALS['wp_settings_fields'], $GLOBALS['wp_settings_sections'] );
		parent::tear_down();
	}

	private function kind_post( $kind ) {
		$id = self::factory()->post->create();
		set_post_kind( $id, $kind );
		return $id;
	}

	/**
	 * Returns the values a browser would submit for the table as it is shown.
	 *
	 * @return array Submitted fields.
	 */
	private function submitted() {
		ob_start();
		Kind_Config::kinds_callback();
		$doc = new DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8"?><html><body>' . ob_get_clean() . '</body></html>', LIBXML_NOERROR );
		$pairs = array();
		foreach ( $doc->getElementsByTagName( 'input' ) as $input ) {
			if ( ! $input->hasAttribute( 'name' ) || $input->hasAttribute( 'disabled' ) ) {
				continue;
			}
			if ( 'checkbox' === $input->getAttribute( 'type' ) && ! $input->hasAttribute( 'checked' ) ) {
				continue;
			}
			$pairs[] = rawurlencode( $input->getAttribute( 'name' ) ) . '=' . rawurlencode( $input->getAttribute( 'value' ) );
		}
		parse_str( implode( '&', $pairs ), $fields );
		return $fields;
	}

	public function test_saving_the_table_unchanged_keeps_every_choice() {
		// Weather has no row in the table; its stored choices are kept.
		$stored = array(
			'kind_termslist' => array( 'article', 'bookmark', 'note', 'weather' ),
			'kind_firehose'  => array( 'article', 'like', 'weather' ),
			'kind_noindex'   => array( 'bookmark', 'weather' ),
		);
		foreach ( $stored as $name => $value ) {
			update_option( $name, $value );
		}
		$fields = $this->submitted();
		foreach ( $stored as $name => $value ) {
			update_option( $name, $fields[ $name ] );
			$this->assertEqualSets( $value, get_option( $name ), $name );
		}
	}

	public function test_defaults_show_every_kind_everywhere() {
		update_option( 'kind_firehose', array() );
		update_option( 'kind_noindex', array() );
		$fields = $this->submitted();
		$this->assertContains( 'bookmark', $fields['kind_firehose'] );
		$this->assertSame( array(), Kind_Config::sanitize_main_feed( $fields['kind_firehose'] ) );
		$this->assertSame( array(), Kind_Config::sanitize_kind_list( $fields['kind_noindex'] ) );
	}

	public function test_table_explains_its_columns() {
		Kind_Config::admin_init();
		ob_start();
		do_settings_sections( 'iwt_options' );
		$html = ob_get_clean();
		foreach ( array( 'your home page', 'Google, Bing', 'does not change posts', 'aria-label="Bookmark: Search engines"' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
	}

	public function test_only_posts_of_hidden_kinds_are_noindexed() {
		$bookmark = $this->kind_post( 'bookmark' );
		$article  = $this->kind_post( 'article' );

		$this->go_to( get_permalink( $bookmark ) );
		$this->assertArrayNotHasKey( 'noindex', apply_filters( 'wp_robots', array() ) );

		update_option( 'kind_noindex', array( 'bookmark' ) );
		$this->assertTrue( apply_filters( 'wp_robots', array() )['noindex'] );
		$this->go_to( get_permalink( $article ) );
		$this->assertArrayNotHasKey( 'noindex', apply_filters( 'wp_robots', array() ) );
		$this->go_to( home_url( '/' ) );
		$this->assertArrayNotHasKey( 'noindex', apply_filters( 'wp_robots', array() ) );
	}

	public function test_hidden_kinds_are_left_out_of_the_sitemap() {
		$bookmark = $this->kind_post( 'bookmark' );
		$article  = $this->kind_post( 'article' );
		$sitemap  = new WP_Sitemaps_Posts();
		$this->assertCount( 2, $sitemap->get_url_list( 1, 'post' ) );

		update_option( 'kind_noindex', array( 'bookmark' ) );
		$this->assertSame( array( get_permalink( $article ) ), wp_list_pluck( $sitemap->get_url_list( 1, 'post' ), 'loc' ) );
		$this->assertSame( array(), Kind_Taxonomy::sitemap_query_args( array(), 'page' ) );
	}

	public function test_sitemap_keeps_an_existing_tax_query() {
		update_option( 'kind_noindex', array( 'bookmark' ) );
		$existing = array( array( 'taxonomy' => 'category', 'terms' => array( 1 ) ) );
		$args     = Kind_Taxonomy::sitemap_query_args( array( 'tax_query' => $existing ), 'post' );
		$this->assertSame( $existing, $args['tax_query'][0] );
		$this->assertSame( 'NOT IN', $args['tax_query'][1]['operator'] );
	}
}
