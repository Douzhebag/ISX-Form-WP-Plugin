<?php

namespace ISXF;

use ISXF\Ajax\SubmissionController;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * REST endpoints for sites that render the form themselves (headless front ends).
 *
 * GET  /wp-json/isxf/v1/forms/{id}         What the shortcode already prints publicly.
 * POST /wp-json/isxf/v1/forms/{id}/entries Server-to-server submission, administrators
 *      only (application password): the caller states the visitor's IP, which the rate
 *      limit relies on. CAPTCHA and every other check still apply.
 */
class Rest {

    /**
     * Shared submission logic.
     *
     * @var SubmissionController
     */
    private $submissions;

    public function __construct( SubmissionController $submissions ) {
        $this->submissions = $submissions;
        add_action( 'rest_api_init', [ $this, 'register' ] );
    }

    public function register() {
        register_rest_route( 'isxf/v1', '/forms/(?P<id>\d+)', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_form' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( 'isxf/v1', '/forms/(?P<id>\d+)/entries', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'submit' ],
            'permission_callback' => static function () {
                return current_user_can( 'manage_options' );
            },
        ] );
    }

    /**
     * Describe one published form.
     *
     * @param \WP_REST_Request $request Request with the form ID.
     * @return \WP_REST_Response|\WP_Error
     */
    public function get_form( $request ) {
        $form = self::published_form( $request['id'] );
        if ( is_wp_error( $form ) ) return $form;
        $fields = get_post_meta( $form->ID, '_isxf_form_fields', true );

        $service = get_option( 'isxf_captcha_service', 'google' );
        return rest_ensure_response( [
            'id'             => $form->ID,
            'title'          => $form->post_title,
            'button_label'   => Frontend::button_label( $form->ID ),
            'fields'         => array_map( [ self::class, 'field' ], array_values( $fields ) ),
            'max_upload'     => Files::MAX_TOTAL_BYTES,
            'captcha'        => [
                'service'  => $service,
                'site_key' => (string) get_option( $service === 'google' ? 'isxf_recaptcha_site_key' : 'isxf_turnstile_site_key', '' ),
            ],
        ] );
    }

    /**
     * Submit the form on behalf of a visitor (multipart body, field names as in get_form()).
     *
     * @param \WP_REST_Request $request Request with the form ID and the X-ISXF-Client-IP header.
     * @return \WP_REST_Response|\WP_Error
     */
    public function submit( $request ) {
        $form = self::published_form( $request['id'] );
        if ( is_wp_error( $form ) ) return $form;

        $ip = filter_var( $request->get_header( 'x_isxf_client_ip' ), FILTER_VALIDATE_IP );
        if ( ! $ip ) {
            return new \WP_Error( 'isxf_client_ip', 'X-ISXF-Client-IP is required', [ 'status' => 400 ] );
        }

        $result = $this->submissions->process( $form->ID, $ip );
        if ( is_wp_error( $result ) ) {
            $result->add_data( [ 'status' => 422 ] );
            return $result;
        }
        return rest_ensure_response( [ 'message' => $result ] );
    }

    /**
     * The form, or a 404 error when it does not exist, is not published or has no fields.
     *
     * @param int|string $id Form post ID.
     * @return \WP_Post|\WP_Error
     */
    private static function published_form( $id ) {
        $form = get_post( (int) $id );
        if ( ! $form || $form->post_type !== 'isxf_form' || $form->post_status !== 'publish' || ! is_array( get_post_meta( $form->ID, '_isxf_form_fields', true ) ) ) {
            return new \WP_Error( 'isxf_form_not_found', __( 'Form data not found.', 'insightx-form' ), [ 'status' => 404 ] );
        }
        return $form;
    }

    private static function field( $field ) {
        $is_file = $field['type'] === 'file';
        return [
            'name'        => $field['name'],
            'label'       => $field['label'],
            'type'        => $field['type'],
            'placeholder' => $field['placeholder'] ?? '',
            'options'     => $is_file ? [] : array_values( array_filter( array_map( 'trim', explode( ',', $field['options'] ?? '' ) ), 'strlen' ) ),
            'extensions'  => $is_file ? Files::extensions( $field ) : [],
            'width'       => ( $field['width'] ?? '100' ) === '50' ? 50 : 100,
            'required'    => ( $field['required'] ?? 'no' ) === 'yes',
        ];
    }
}
