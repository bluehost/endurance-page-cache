<?php

/**
 * Class ReconcileHtaccessTest
 */
class ReconcileHtaccessTest extends WP_UnitTestCase {

	const WP_BLOCK = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n</IfModule>\n\n# END WordPress\n";

	/**
	 * @var Endurance_Page_Cache
	 */
	protected $instance;

	/**
	 * @var string
	 */
	protected $path;

	/**
	 * Contents of .htaccess before the test, or false if there was none.
	 *
	 * @var string|false
	 */
	protected $original;

	/**
	 * Start every test with only the WordPress block, in wp-admin, with file caching on.
	 */
	public function setUp(): void
	{
		parent::setUp();
		update_option( 'endurance_file_enabled', 1 );
		$this->instance = new Endurance_Page_Cache();
		$this->path     = ABSPATH . '.htaccess';
		$this->original = file_exists( $this->path ) ? file_get_contents( $this->path ) : false;

		// Each instance created in a test hooks into these two options, and instances then
		// update each other's option without end. Only the .htaccess hooks matter here.
		remove_all_filters( 'pre_update_option_endurance_cache_level' );
		remove_all_filters( 'pre_update_option_mm_cache_settings' );

		set_current_screen( 'dashboard' );
		update_option( 'endurance_cache_level', 2 );
		file_put_contents( $this->path, self::WP_BLOCK );
	}

	/**
	 * Put the original .htaccess back.
	 */
	public function tearDown(): void
	{
		if ( false === $this->original ) {
			unlink( $this->path );
		} else {
			file_put_contents( $this->path, $this->original );
		}
		parent::tearDown();
	}

	/**
	 * Runs a reconcile and tells whether it wrote to .htaccess.
	 *
	 * @return bool
	 */
	protected function reconcile_writes() {
		$old = time() - 1000;
		touch( $this->path, $old );
		$this->instance->nfd_reconcile_epc_htaccess();
		clearstatcache();
		return filemtime( $this->path ) !== $old;
	}

	/**
	 * The block is written once, next to an untouched WordPress block, and then left alone.
	 */
	public function test_writes_only_when_rules_change() {
		$this->assertTrue( $this->reconcile_writes(), 'The EPC block should be added.' );

		$contents = file_get_contents( $this->path );
		$this->assertStringContainsString( 'wp-content/endurance-page-cache/ - [L]', $contents );
		$this->assertStringNotContainsString( 'RewriteRule ^/', $contents );
		$this->assertStringEndsWith( "# END NFD EPC\n" . self::WP_BLOCK, $contents );

		$this->assertFalse( $this->reconcile_writes(), 'Nothing changed, so nothing should be written.' );

		update_option( 'epc_skip_404_handling', 1 );
		$this->assertTrue( $this->reconcile_writes(), 'Changed rules should be written.' );
		$this->assertStringContainsString( 'RewriteRule .* - [L]', file_get_contents( $this->path ) );
		$this->assertStringEndsWith( self::WP_BLOCK, file_get_contents( $this->path ) );
	}

	/**
	 * While another process holds the lock the file is left alone; the next reconcile catches up.
	 */
	public function test_does_not_write_while_file_is_locked() {
		$fp = fopen( $this->path, 'r+' );
		$this->assertTrue( flock( $fp, LOCK_EX ) );

		$this->assertFalse( $this->reconcile_writes() );
		$this->assertSame( self::WP_BLOCK, file_get_contents( $this->path ) );

		flock( $fp, LOCK_UN );
		fclose( $fp );

		$this->assertTrue( $this->reconcile_writes() );
	}

	/**
	 * Turning caching off removes only the EPC block and leaves no leftover bytes.
	 */
	public function test_removes_only_its_own_block() {
		$this->reconcile_writes();
		$this->assertStringContainsString( '# BEGIN NFD EPC', file_get_contents( $this->path ) );

		update_option( 'endurance_cache_level', 0 );
		$this->reconcile_writes();

		$this->assertSame( self::WP_BLOCK, file_get_contents( $this->path ) );
	}

	/**
	 * Rules above and below the WordPress block are kept, also next to an EPC block that lost its END marker.
	 */
	public function test_keeps_other_rules() {
		$above = "Redirect 301 /old /new\n";
		$below = "\nRedirect 301 /older /newer\n";

		file_put_contents( $this->path, $above . self::WP_BLOCK . $below );
		$this->reconcile_writes();
		$epc_block = $this->epc_block();
		$this->assertSame( $above . "\n" . $epc_block . self::WP_BLOCK . $below, file_get_contents( $this->path ) );

		file_put_contents( $this->path, "# BEGIN NFD EPC\n" . self::WP_BLOCK . $epc_block . $below );
		$this->reconcile_writes();
		$this->assertStringContainsString( self::WP_BLOCK, file_get_contents( $this->path ) );
		$this->assertStringContainsString( $below, file_get_contents( $this->path ) );
	}

	/**
	 * Without a WordPress block, the EPC block goes last.
	 */
	public function test_appends_when_there_is_no_wordpress_block() {
		file_put_contents( $this->path, "Redirect 301 /old /new\n" );
		$this->reconcile_writes();
		$this->assertSame( "Redirect 301 /old /new\n\n" . $this->epc_block(), file_get_contents( $this->path ) );
	}

	/**
	 * A second, outdated EPC block is removed, also when the first one is correct.
	 */
	public function test_removes_duplicate_blocks() {
		$this->reconcile_writes();
		$correct = file_get_contents( $this->path );

		file_put_contents( $this->path, $correct . "# BEGIN NFD EPC\nExpiresDefault \"access plus 9 years\"\n# END NFD EPC\n" );
		$this->assertTrue( $this->reconcile_writes() );
		$this->assertSame( $correct, file_get_contents( $this->path ) );
	}

	/**
	 * Rules that EPC 2.2.2 wrote inside the WordPress block are taken out. The other rules stay as
	 * they are, and no line is joined to the one before it, which Apache answers with a 500.
	 *
	 * @param string $comment Comment lines below the BEGIN marker; WordPress translates them.
	 *
	 * @dataProvider wordpress_comments
	 */
	public function test_scrubs_old_rules_from_wordpress_block( $comment ) {
		$expires  = "<IfModule mod_expires.c>\n\tExpiresActive On\n</IfModule>\n";
		$headers  = "<IfModule mod_headers.c>\n\tHeader set X-Endurance-Cache-Level \"2\"\n</IfModule>\n";
		$rewrites = "<IfModule mod_rewrite.c>\nRewriteRule ^(.*)$ /wp-content/endurance-page-cache/$1/_index.html [L]\n</IfModule>\n";
		$native   = "<IfModule mod_rewrite.c>\nRewriteRule ^index\\.php$ - [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?wp-admin$ $1wp-admin/ [R=301,L]\n</IfModule>\n";

		file_put_contents( $this->path, "# BEGIN WordPress\n" . $comment . $expires . $headers . $rewrites . $native . $expires . "# END WordPress\n" );
		$this->reconcile_writes();

		$wp_block = strstr( file_get_contents( $this->path ), '# BEGIN WordPress' );
		$this->assertSame( "# BEGIN WordPress\n" . $comment . $native . "# END WordPress\n", $wp_block );
	}

	/**
	 * Header rules of another plugin that stand before the old EPC headers stay complete.
	 */
	public function test_keeps_header_rules_of_other_plugins() {
		$other = "<FilesMatch \"\\.(ttf|woff2)$\">\n<IfModule mod_headers.c>\nHeader set Access-Control-Allow-Origin \"*\"\n</IfModule>\n</FilesMatch>\n";
		$epc   = "<IfModule mod_headers.c>\n\tHeader set X-Endurance-Cache-Level \"2\"\n</IfModule>\n";
		file_put_contents( $this->path, str_replace( "# BEGIN WordPress\n", "# BEGIN WordPress\n" . $other . $epc, self::WP_BLOCK ) );
		$this->reconcile_writes();
		$this->assertStringEndsWith( str_replace( "# BEGIN WordPress\n", "# BEGIN WordPress\n" . $other, self::WP_BLOCK ), file_get_contents( $this->path ) );
	}

	/**
	 * An opening tag that an earlier version joined to the English comment gets its own line back.
	 */
	public function test_splits_tag_joined_to_comment() {
		$comment = "# BEGIN WordPress\n# Any changes to the directives between these markers will be overwritten.";
		$rules   = str_replace( "# BEGIN WordPress\n", '', self::WP_BLOCK );
		file_put_contents( $this->path, $comment . $rules );
		$this->reconcile_writes();
		$this->assertStringEndsWith( $comment . "\n" . $rules, file_get_contents( $this->path ) );
	}

	/**
	 * When taking rules out would leave a closing tag without its opening tag, the WordPress block stays as it is.
	 */
	public function test_leaves_nested_rules_in_wordpress_block() {
		$nested   = "<IfModule mod_expires.c>\n<ifmodule mod_headers.c>\nHeader set X-Custom 1\n</ifmodule>\nExpiresActive On\n</IfModule>\n";
		$wp_block = str_replace( "# BEGIN WordPress\n", "# BEGIN WordPress\n" . $nested, self::WP_BLOCK );
		file_put_contents( $this->path, $wp_block );
		$this->reconcile_writes();
		$this->assertStringEndsWith( "# END NFD EPC\n" . $wp_block, file_get_contents( $this->path ) );
	}

	/**
	 * Sections and blocks of any length are handled: old EPC rules go, everything else stays.
	 */
	public function test_handles_very_long_rules() {
		$long = "<IfModule mod_headers.c>\n" . str_repeat( "Header set X-Custom \"12345\"\n", 20000 ) . "</IfModule>\n";
		$epc  = "<IfModule mod_headers.c>\n\tHeader set X-Endurance-Cache-Level \"2\"\n</IfModule>\n";
		file_put_contents( $this->path, str_replace( "# BEGIN WordPress\n", "# BEGIN WordPress\n" . $epc . $long, self::WP_BLOCK ) );
		$this->reconcile_writes();
		$this->assertStringEndsWith( "# END NFD EPC\n" . str_replace( "# BEGIN WordPress\n", "# BEGIN WordPress\n" . $long, self::WP_BLOCK ), file_get_contents( $this->path ) );

		// An outdated EPC block that someone else's rules made very long.
		file_put_contents( $this->path, "# BEGIN NFD EPC\n" . str_repeat( "Deny from 192.0.2.1 # x\n", 20000 ) . "# END NFD EPC\n" . self::WP_BLOCK );
		$this->reconcile_writes();
		$this->assertSame( $this->epc_block() . self::WP_BLOCK, file_get_contents( $this->path ) );
		$this->assertStringNotContainsString( 'Deny from', file_get_contents( $this->path ) );
	}

	/**
	 * When PCRE gives up on a pattern, .htaccess is left as it is.
	 *
	 * @param int $limit Value for pcre.backtrack_limit.
	 *
	 * @dataProvider backtrack_limits
	 */
	public function test_does_not_write_when_a_pattern_fails( $limit ) {
		$headers  = "<IfModule mod_headers.c>\n" . str_repeat( "Header set X-Custom 1\n", 500 ) . "</IfModule>\n";
		$contents = str_replace( "# BEGIN WordPress\n", "# BEGIN WordPress\n" . $headers, self::WP_BLOCK );
		file_put_contents( $this->path, $contents );

		$old = array( ini_get( 'pcre.jit' ), ini_get( 'pcre.backtrack_limit' ) );
		ini_set( 'pcre.jit', '0' );
		ini_set( 'pcre.backtrack_limit', (string) $limit );
		try {
			$this->reconcile_writes();
		} finally {
			ini_set( 'pcre.jit', $old[0] );
			ini_set( 'pcre.backtrack_limit', $old[1] );
		}

		$this->assertStringEndsWith( $contents, file_get_contents( $this->path ) );
	}

	/**
	 * Data provider for test_does_not_write_when_a_pattern_fails().
	 *
	 * @return array
	 */
	public function backtrack_limits() {
		return array( array( 10 ), array( 50 ), array( 200 ), array( 1000 ), array( 5000 ), array( 12000 ), array( 30000 ) );
	}

	/**
	 * When the file cannot be shortened after a write, the old contents are put back.
	 */
	public function test_restores_contents_when_truncate_fails() {
		$this->reconcile_writes();
		$contents = $this->epc_block() . file_get_contents( $this->path );
		file_put_contents( $this->path, $contents );

		require_once __DIR__ . '/NoTruncateStream.php';
		stream_wrapper_unregister( 'file' );
		stream_wrapper_register( 'file', 'NoTruncateStream' );
		try {
			$this->instance->nfd_reconcile_epc_htaccess();
		} finally {
			stream_wrapper_restore( 'file' );
		}
		$this->assertGreaterThan( 0, NoTruncateStream::$refused );
		$this->assertSame( $contents, file_get_contents( $this->path ) );
	}

	/**
	 * A correct EPC block below or inside the WordPress block moves above it, with one write.
	 */
	public function test_moves_block_above_wordpress_block() {
		$this->reconcile_writes();
		$epc_block = $this->epc_block();
		$inside    = str_replace( "# END WordPress\n", $epc_block . "# END WordPress\n", self::WP_BLOCK );

		foreach ( array( self::WP_BLOCK . $epc_block, $inside ) as $contents ) {
			file_put_contents( $this->path, $contents );
			$this->assertTrue( $this->reconcile_writes() );
			$this->assertSame( $epc_block . self::WP_BLOCK, file_get_contents( $this->path ) );
			$this->assertFalse( $this->reconcile_writes(), 'One write should be enough.' );
		}
	}

	/**
	 * In a section shared with other rules, only the old EPC rules are taken out.
	 */
	public function test_keeps_other_rules_in_shared_sections() {
		$cors    = "<IfModule mod_headers.c>\nHeader set Access-Control-Allow-Origin \"*\"\nHeader set X-nginx-cache-status \"on\"\n</IfModule>\n";
		$custom  = "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule ^promo$ /sale [R=302,L]\n</IfModule>\n";
		$skip404 = "\tRewriteCond %{REQUEST_FILENAME} !-f\n\tRewriteCond %{REQUEST_FILENAME} !-d\n\tRewriteCond %{REQUEST_URI} !(robots\\.txt|[a-z0-9_\\-]*sitemap[a-z0-9_\\.\\-]*\\.(xml|xsl|html)(\\.gz)?)\n\tRewriteCond %{REQUEST_URI} \\.(css|htc|less|js|zip)$ [NC]\n\tRewriteRule .* - [L]\n";
		$old     = "<IfModule mod_rewrite.c>\n\tRewriteEngine On\n" . $skip404 . "</IfModule>\n"
			. str_replace( 'Header set Access', "Header set X-Endurance-Cache-Level \"2\"\nHeader set X-nginx-cache \"WordPress\"\nHeader set Access", $cors )
			. str_replace( "RewriteEngine On\n", "RewriteEngine On\n" . $skip404, $custom );

		file_put_contents( $this->path, str_replace( "# BEGIN WordPress\n", "# BEGIN WordPress\n" . $old, self::WP_BLOCK ) );
		$this->reconcile_writes();
		$this->assertStringEndsWith( str_replace( "# BEGIN WordPress\n", "# BEGIN WordPress\n" . $cors . $custom, self::WP_BLOCK ), file_get_contents( $this->path ) );
	}

	/**
	 * The section with WordPress's own rules is never removed, also when it mentions the page cache.
	 */
	public function test_never_removes_native_rules() {
		$wp_block = str_replace( "RewriteBase /\n", "RewriteBase /\nRewriteRule ^wp-content/endurance-page-cache/ - [L]\n", self::WP_BLOCK );
		$epc      = "<IfModule mod_headers.c>\n\tHeader set X-Endurance-Cache-Level \"2\"\n</IfModule>\n";
		file_put_contents( $this->path, str_replace( "# BEGIN WordPress\n", "# BEGIN WordPress\n" . $epc, $wp_block ) );
		$this->reconcile_writes();
		$this->assertStringEndsWith( "# END NFD EPC\n" . $wp_block, file_get_contents( $this->path ) );
	}

	/**
	 * A BEGIN marker without an END does not cause a write on every request.
	 */
	public function test_stops_writing_with_an_unclosed_block() {
		file_put_contents( $this->path, "# BEGIN NFD EPC\n" . self::WP_BLOCK );
		$this->reconcile_writes();
		$this->assertFalse( $this->reconcile_writes() );
	}

	/**
	 * Data provider for test_scrubs_old_rules_from_wordpress_block().
	 *
	 * @return array
	 */
	public function wordpress_comments() {
		return array(
			'English'              => array( "# Any changes to the directives between these markers will be overwritten.\n" ),
			'German'               => array( "# Alle Aenderungen zwischen diesen Markierungen werden ueberschrieben.\n" ),
			'before WordPress 5.3' => array( '' ),
		);
	}

	/**
	 * The EPC block as it is in .htaccess now.
	 *
	 * @return string
	 */
	protected function epc_block() {
		preg_match( '/^# BEGIN NFD EPC\n.*?\n# END NFD EPC\n/ms', file_get_contents( $this->path ), $matches );
		return $matches[0];
	}
}
