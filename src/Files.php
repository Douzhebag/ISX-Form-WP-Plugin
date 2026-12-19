<?php

namespace ISXF;

use ISXF\Repository\EntryRepository;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Files uploaded through "file" fields.
 *
 * Uploads never become media-library attachments: they live in
 * uploads/isxf-private/ under a random name, are listed in the entry's
 * entry_files column, and are served only through an admin-only download
 * action. They are removed together with their entry.
 */
class Files {

    const DIR = 'isxf-private';

    /** Limit for all files of one submission; they are sent as email attachments. */
    const MAX_TOTAL_BYTES = 10485760;

    /** Every extension a form may accept, with its MIME type. No HTML/SVG. */
    const MIMES = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    const DEFAULT_EXTENSIONS = [ 'pdf', 'jpg', 'jpeg', 'png' ];

    /**
     * Moves an upload into place. Replaced in tests, where move_uploaded_file() always refuses.
     *
     * @var callable
     */
    public static $mover = 'move_uploaded_file';

    public function __construct() {
        add_action( 'admin_post_isxf_download_file', [ $this, 'handle_download' ] );
    }

    /**
     * Extensions a field accepts: its Options column, limited to the known types.
     *
     * @param array $field Field definition.
     * @return string[]
     */
    public static function extensions( $field ) {
        $wanted = preg_split( '/[\s,.]+/', strtolower( $field['options'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY );
        $known  = array_values( array_intersect( array_keys( self::MIMES ), $wanted ) );
        return $known ? $known : self::DEFAULT_EXTENSIONS;
    }

    /**
     * Check the upload of one field without storing it.
     *
     * @param array $field Field definition.
     * @return array|null|\WP_Error [label, name, tmp, ext, size]; null when nothing was sent.
     */
    public static function check( $field ) {
        $file = $_FILES[ $field['name'] ] ?? null;
        if ( ! is_array( $file ) || is_array( $file['error'] ) || UPLOAD_ERR_NO_FILE === $file['error'] ) {
            return null;
        }
        if ( in_array( $file['error'], [ UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ], true ) ) {
            return self::too_large();
        }
        if ( UPLOAD_ERR_OK !== $file['error'] ) {
            /* translators: %s: field label. */
            return new \WP_Error( 'upload', sprintf( __( 'Could not upload the file: %s', 'insightx-form' ), $field['label'] ) );
        }

        $name  = sanitize_text_field( wp_basename( $file['name'] ) );
        $mimes = array_intersect_key( self::MIMES, array_flip( self::extensions( $field ) ) );
        $type  = wp_check_filetype_and_ext( $file['tmp_name'], $name, $mimes );
        if ( ! $type['ext'] || ! filesize( $file['tmp_name'] ) ) {
            return new \WP_Error( 'type', sprintf(
                /* translators: 1: field label, 2: list of accepted file types. */
                __( '%1$s: only %2$s files are accepted', 'insightx-form' ),
                $field['label'],
                strtoupper( implode( ', ', self::extensions( $field ) ) )
            ) );
        }

        return [
            'label' => $field['label'],
            'name'  => $name,
            'tmp'   => $file['tmp_name'],
            'ext'   => $type['ext'],
            'size'  => filesize( $file['tmp_name'] ),
        ];
    }

    /**
     * Error for uploads over the size limit.
     *
     * @return \WP_Error
     */
    public static function too_large() {
        return new \WP_Error( 'size', sprintf(
            /* translators: %s: size such as "10 MB". */
            __( 'Attached files must not exceed %s in total', 'insightx-form' ),
            size_format( self::MAX_TOTAL_BYTES )
        ) );
    }

    /**
     * Move checked uploads into the private folder. All or nothing.
     *
     * @param array[] $uploads Results of check().
     * @return array[]|\WP_Error Rows for the entry_files column: [label, name, file, size].
     */
    public static function store( $uploads ) {
        if ( ! $uploads ) return [];
        if ( array_sum( array_column( $uploads, 'size' ) ) > self::MAX_TOTAL_BYTES ) {
            return self::too_large();
        }

        $stored = [];
        $dir    = self::ensure_dir();
        foreach ( $uploads as $upload ) {
            $file = bin2hex( random_bytes( 16 ) ) . '.' . $upload['ext'];
            if ( ! $dir || ! call_user_func( self::$mover, $upload['tmp'], $dir . $file ) ) {
                self::delete( $stored );
                isxf_log_error( 'Could not store an uploaded file in ' . self::dir() );
                /* translators: %s: field label. */
                return new \WP_Error( 'upload', sprintf( __( 'Could not upload the file: %s', 'insightx-form' ), $upload['label'] ) );
            }
            chmod( $dir . $file, 0640 );
            $stored[] = [ 'label' => $upload['label'], 'name' => $upload['name'], 'file' => $file, 'size' => $upload['size'] ];
        }
        return $stored;
    }

    /**
     * Attachments for wp_mail(): original file name => path.
     *
     * @param array[] $files Rows from store().
     * @return string[]
     */
    public static function attachments( $files ) {
        $attachments = [];
        foreach ( $files as $i => $file ) {
            $name = isset( $attachments[ $file['name'] ] ) ? ( $i + 1 ) . '-' . $file['name'] : $file['name'];
            $attachments[ $name ] = self::dir() . $file['file'];
        }
        return $attachments;
    }

    /**
     * Delete stored files.
     *
     * @param array[] $files Rows from store().
     */
    public static function delete( $files ) {
        foreach ( (array) $files as $file ) {
            $path = self::path( $file );
            if ( $path ) wp_delete_file( $path );
        }
    }

    /** Remove the whole folder (plugin uninstall). */
    public static function delete_all() {
        foreach ( [ '*', '.htaccess' ] as $pattern ) {
            array_map( 'wp_delete_file', glob( self::dir() . $pattern ) ?: [] );
        }
        if ( is_dir( self::dir() ) ) rmdir( self::dir() );
    }

    /**
     * Files listed in an entry row.
     *
     * @param object $row Entry row.
     * @return array[]
     */
    public static function of_entry( $row ) {
        $files = json_decode( $row->entry_files ?? '', true );
        return is_array( $files ) ? $files : [];
    }

    /** Download URL for the admin pages. */
    public static function download_url( $entry_id, $index ) {
        return wp_nonce_url(
            admin_url( 'admin-post.php?action=isxf_download_file&entry=' . (int) $entry_id . '&file=' . (int) $index ),
            'isxf_download_file_' . (int) $entry_id
        );
    }

    /** Handle the admin-post action: send one file of an entry to an administrator. */
    public function handle_download() {
        $entry_id = intval( $_GET['entry'] ?? 0 );
        check_admin_referer( 'isxf_download_file_' . $entry_id );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Permission denied', 'insightx-form' ), '', 403 );
        }

        $rows = ( new EntryRepository() )->get_files( [ $entry_id ] );
        $file = $rows[ intval( $_GET['file'] ?? -1 ) ] ?? null;
        $path = $file ? self::path( $file ) : '';
        if ( ! $path ) {
            wp_die( esc_html__( 'File not found', 'insightx-form' ), '', 404 );
        }

        nocache_headers();
        header( 'Content-Type: application/octet-stream' );
        header( 'X-Content-Type-Options: nosniff' );
        header( "Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode( $file['name'] ) );
        header( 'Content-Length: ' . filesize( $path ) );
        while ( ob_get_level() ) ob_end_clean();
        readfile( $path );
        exit;
    }

    /** Absolute path of a stored file, '' when missing or not one of ours. */
    private static function path( $file ) {
        $name = $file['file'] ?? '';
        if ( ! preg_match( '/^[0-9a-f]{32}\.[a-z]{3,4}$/', $name ) ) return '';
        return is_file( self::dir() . $name ) ? self::dir() . $name : '';
    }

    private static function dir() {
        return trailingslashit( wp_upload_dir( null, false )['basedir'] ) . self::DIR . '/';
    }

    /** Create the folder, closed to direct access where .htaccess works. */
    private static function ensure_dir() {
        $dir = self::dir();
        if ( ! wp_mkdir_p( $dir ) ) return '';
        if ( ! file_exists( $dir . 'index.html' ) ) {
            file_put_contents( $dir . 'index.html', '' );
            file_put_contents( $dir . '.htaccess', "Require all denied\n" );
        }
        return $dir;
    }
}
