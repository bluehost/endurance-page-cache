<?php

/**
 * Stream wrapper for file:// that passes everything on, except that shortening a file fails.
 */
class NoTruncateStream {

	/**
	 * How many truncates were refused.
	 *
	 * @var int
	 */
	public static $refused = 0;

	/**
	 * Set by PHP.
	 *
	 * @var resource|null
	 */
	public $context;

	/**
	 * @var resource
	 */
	private $handle;

	/**
	 * Runs a callback with PHP's own file:// wrapper.
	 */
	private static function native( $callback ) {
		stream_wrapper_restore( 'file' );
		try {
			return $callback();
		} finally {
			stream_wrapper_unregister( 'file' );
			stream_wrapper_register( 'file', __CLASS__ );
		}
	}

	public function stream_open( $path, $mode ) {
		$this->handle = self::native( function () use ( $path, $mode ) { return fopen( $path, $mode ); } );
		return (bool) $this->handle;
	}

	public function url_stat( $path ) {
		return self::native( function () use ( $path ) { return @stat( $path ); } );
	}

	public function stream_truncate( $size ) {
		$stat = fstat( $this->handle );
		if ( $size < $stat['size'] ) {
			++self::$refused;
			return false;
		}
		return ftruncate( $this->handle, $size );
	}

	public function stream_read( $count ) { return fread( $this->handle, $count ); }
	public function stream_write( $data ) { return fwrite( $this->handle, $data ); }
	public function stream_eof() { return feof( $this->handle ); }
	public function stream_tell() { return ftell( $this->handle ); }
	public function stream_seek( $offset, $whence ) { return 0 === fseek( $this->handle, $offset, $whence ); }
	public function stream_flush() { return fflush( $this->handle ); }
	public function stream_lock( $operation ) { return flock( $this->handle, $operation ); }
	public function stream_stat() { return fstat( $this->handle ); }
	public function stream_set_option() { return false; }
	public function stream_close() { fclose( $this->handle ); }
}
