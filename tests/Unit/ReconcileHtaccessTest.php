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
	 * Old EPC rules inside the WordPress block are taken out; the WordPress rules stay.
	 */
	public function test_scrubs_old_rules_from_wordpress_block() {
		$old_rules = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule ^(.*)$ /wp-content/endurance-page-cache/$1/_index.html [L]\n</IfModule>\n";
		file_put_contents( $this->path, str_replace( "# BEGIN WordPress\n", $old_rules, self::WP_BLOCK ) );

		$this->reconcile_writes();

		$wp_block = strstr( file_get_contents( $this->path ), '# BEGIN WordPress' );
		$this->assertStringNotContainsString( '_index.html', $wp_block );
		$this->assertStringContainsString( 'RewriteRule ^index\.php$ - [L]', $wp_block );
		$this->assertStringContainsString( '# END WordPress', $wp_block );
	}
}
