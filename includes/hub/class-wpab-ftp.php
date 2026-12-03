<?php
/**
 * Modo HUB: acceso FTP, FTPS (explícito) y SFTP (phpseclib) a cualquier web.
 * Las rutas son relativas a la "ruta raíz" configurada en la web.
 *
 * @package WP_Agent_Bridge
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class ) {
		$map = array(
			'phpseclib3\\'             => WPAB_DIR . 'lib/phpseclib/',
			'ParagonIE\\ConstantTime\\' => WPAB_DIR . 'lib/constant_time_encoding/',
		);
		foreach ( $map as $prefix => $dir ) {
			if ( 0 === strpos( $class, $prefix ) ) {
				$file = $dir . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
				if ( is_file( $file ) ) {
					require $file;
				}
			}
		}
	}
);

class WPAB_Ftp {

	const MAX_READ = 2 * MB_IN_BYTES;

	/** @var \phpseclib3\Net\SFTP|null */
	private $sftp;
	/** @var resource|\FTP\Connection|null */
	private $ftp;
	private $root;

	/**
	 * Conecta con los datos FTP de una web.
	 *
	 * @param array $site Web (con ftp cifrado).
	 * @return self|WP_Error
	 */
	public static function connect( array $site ) {
		$cfg = $site['ftp'] ?? array();
		if ( empty( $cfg['protocol'] ) || empty( $cfg['host'] ) ) {
			return new WP_Error( 'wpab_ftp_none', 'Esta web no tiene FTP configurado.' );
		}
		$pass = WPAB_Sites::decrypt( $cfg['pass'] );
		$self = new self();
		$self->root = rtrim( (string) $cfg['root'], '/' ); // Vacío = carpeta de inicio del usuario.

		try {
			if ( 'sftp' === $cfg['protocol'] ) {
				$self->sftp = new \phpseclib3\Net\SFTP( $cfg['host'], (int) ( $cfg['port'] ?: 22 ), 20 );
				if ( ! $self->sftp->login( $cfg['user'], $pass ) ) {
					return new WP_Error( 'wpab_ftp_login', 'SFTP: usuario o contraseña incorrectos.' );
				}
				return $self;
			}
			if ( ! function_exists( 'ftp_connect' ) ) {
				return new WP_Error( 'wpab_ftp_ext', 'La extensión ftp de PHP no está activa en el hub.' );
			}
			$port      = (int) ( $cfg['port'] ?: 21 );
			$self->ftp = 'ftps' === $cfg['protocol'] ? @ftp_ssl_connect( $cfg['host'], $port, 20 ) : @ftp_connect( $cfg['host'], $port, 20 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $self->ftp ) {
				return new WP_Error( 'wpab_ftp_connect', 'No se pudo conectar con ' . $cfg['host'] . ':' . $port );
			}
			if ( ! @ftp_login( $self->ftp, $cfg['user'], $pass ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return new WP_Error( 'wpab_ftp_login', 'FTP: usuario o contraseña incorrectos.' );
			}
			ftp_pasv( $self->ftp, true );
			return $self;
		} catch ( \Throwable $e ) {
			return new WP_Error( 'wpab_ftp_connect', $e->getMessage() );
		}
	}

	public function __destruct() {
		if ( $this->ftp ) {
			ftp_close( $this->ftp );
		}
		if ( $this->sftp ) {
			$this->sftp->disconnect();
		}
	}

	/** Ruta dentro de la raíz configurada (si la raíz está vacía, relativa a la carpeta de inicio). */
	public function path( $relative ) {
		$relative = ltrim( (string) $relative, '/' );
		if ( '' === $this->root ) {
			return '' === $relative ? '.' : $relative;
		}
		return $this->root . '/' . $relative;
	}

	/** @return array|WP_Error */
	public function listing( $relative ) {
		$dir   = $this->path( $relative );
		$items = array();
		if ( $this->sftp ) {
			$raw = $this->sftp->rawlist( $dir );
			if ( false === $raw ) {
				return new WP_Error( 'wpab_ftp', 'No se pudo listar ' . $dir );
			}
			foreach ( $raw as $name => $attr ) {
				if ( '.' !== $name && '..' !== $name ) {
					$items[] = array(
						'name'     => $name,
						'type'     => 2 === ( $attr['type'] ?? 0 ) ? 'dir' : 'file',
						'size'     => $attr['size'] ?? null,
						'modified' => isset( $attr['mtime'] ) ? gmdate( 'Y-m-d H:i:s', $attr['mtime'] ) : null,
					);
				}
			}
		} else {
			$raw = @ftp_mlsd( $this->ftp, $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $raw ) {
				// Servidores sin MLSD: listado en bruto.
				$raw = ftp_rawlist( $this->ftp, $dir );
				return false === $raw ? new WP_Error( 'wpab_ftp', 'No se pudo listar ' . $dir ) : array( 'path' => $dir, 'raw' => $raw );
			}
			foreach ( $raw as $entry ) {
				$entry         = array_change_key_case( $entry ); // Algunos servidores envían Type/Size/Modify.
				$entry['type'] = strtolower( $entry['type'] ?? '' );
				if ( in_array( $entry['type'], array( 'file', 'dir' ), true ) ) {
					$items[] = array(
						'name'     => $entry['name'],
						'type'     => $entry['type'],
						'size'     => isset( $entry['size'] ) ? (int) $entry['size'] : null,
						'modified' => $entry['modify'] ?? null,
					);
				}
			}
		}
		return array(
			'path'  => $dir,
			'items' => $items,
		);
	}

	/** @return array|WP_Error Texto, o base64 si es binario. */
	public function read( $relative ) {
		$file = $this->path( $relative );
		$size = $this->sftp ? $this->sftp->filesize( $file ) : ftp_size( $this->ftp, $file );
		if ( false === $size || $size < 0 ) {
			return new WP_Error( 'wpab_ftp', 'No existe o no se puede leer ' . $file );
		}
		if ( $size > self::MAX_READ ) {
			return new WP_Error( 'wpab_ftp_big', "El archivo ocupa $size bytes (máximo " . self::MAX_READ . ').' );
		}
		if ( $this->sftp ) {
			$data = $this->sftp->get( $file );
		} else {
			$h    = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$data = ftp_fget( $this->ftp, $h, $file, FTP_BINARY ) ? stream_get_contents( $h, -1, 0 ) : false;
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( false === $data ) {
			return new WP_Error( 'wpab_ftp', 'No se pudo leer ' . $file );
		}
		$binary = ! mb_check_encoding( $data, 'UTF-8' );
		return array(
			'path'    => $file,
			'size'    => strlen( $data ),
			'base64'  => $binary,
			'content' => $binary ? base64_encode( $data ) : $data, // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);
	}

	/** @return array|WP_Error */
	public function write( $relative, $data ) {
		$file = $this->path( $relative );
		if ( $this->sftp ) {
			$ok = $this->sftp->put( $file, $data );
		} else {
			$h = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			fwrite( $h, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			rewind( $h );
			$ok = @ftp_fput( $this->ftp, $file, $h, FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return $ok ? array( 'written' => $file, 'bytes' => strlen( $data ) ) : new WP_Error( 'wpab_ftp', 'No se pudo escribir ' . $file );
	}

	/** Borra un archivo o una carpeta vacía. @return array|WP_Error */
	public function delete( $relative ) {
		$target = $this->path( $relative );
		if ( $this->sftp ) {
			$ok = $this->sftp->delete( $target, false );
		} else {
			$ok = @ftp_delete( $this->ftp, $target ) || @ftp_rmdir( $this->ftp, $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		return $ok ? array( 'deleted' => $target ) : new WP_Error( 'wpab_ftp', 'No se pudo borrar ' . $target . ' (las carpetas deben estar vacías).' );
	}

	/** @return array|WP_Error */
	public function rename( $from, $to ) {
		$from = $this->path( $from );
		$to   = $this->path( $to );
		$ok   = $this->sftp ? $this->sftp->rename( $from, $to ) : @ftp_rename( $this->ftp, $from, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return $ok ? array( 'renamed' => $from, 'to' => $to ) : new WP_Error( 'wpab_ftp', 'No se pudo renombrar ' . $from );
	}

	/** @return array|WP_Error */
	public function mkdir( $relative ) {
		$dir = $this->path( $relative );
		$ok  = $this->sftp ? $this->sftp->mkdir( $dir ) : false !== @ftp_mkdir( $this->ftp, $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return $ok ? array( 'created' => $dir ) : new WP_Error( 'wpab_ftp', 'No se pudo crear ' . $dir );
	}
}
