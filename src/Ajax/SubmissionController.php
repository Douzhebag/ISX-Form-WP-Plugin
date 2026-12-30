<?php

namespace ISXF\Ajax;

use ISXF\Files;
use ISXF\Frontend;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Public form-submission endpoint (Phase 2.4 — see docs/ROADMAP.md).
 *
 * Action: isxf_submit_form (wp_ajax + wp_ajax_nopriv).
 * Honeypot, CAPTCHA (google/turnstile) with fail-close, rate limit,
 * sanitization, customer/admin emails and the phpmailer SMTP configuration
 * (Basic + XOAUTH2, inherited from AbstractAjaxController).
 * Code moved verbatim out of the former ISXF\AjaxHandler — no behavior change.
 */
class SubmissionController extends AbstractAjaxController {

    public function __construct() {
        add_action( 'wp_ajax_isxf_submit_form', [ $this, 'handle_secure_submission' ] );
        add_action( 'wp_ajax_nopriv_isxf_submit_form', [ $this, 'handle_secure_submission' ] );
    }

    public function handle_secure_submission() {
        check_ajax_referer( 'isxf_secure_nonce', 'isxf_nonce' );

        $result = $this->process( intval( $_POST['isxf_form_id'] ?? 0 ), $this->get_client_ip() );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }
        wp_send_json_success( [ 'message' => $result ] );
    }

    /**
     * Validate, store and email the submission in $_POST / $_FILES.
     *
     * @param int    $form_id Form post ID.
     * @param string $user_ip Submitter IP, used for the rate limit.
     * @return string|\WP_Error Message for the visitor.
     */
    public function process( $form_id, $user_ip ) {
        if ( ! empty( $_POST['isxf_website_url_trap'] ) ) return 'Success';

        $captcha_service = get_option( 'isxf_captcha_service', 'google' );
        $captcha_required = ( get_option( 'isxf_captcha_required', 'yes' ) === 'yes' );

        if ( $captcha_service === 'google' ) {
            $secret_key = get_option( 'isxf_recaptcha_secret_key' );
            if ( empty( $secret_key ) && $captcha_required ) {
                // fail-close: บังคับใช้ CAPTCHA แต่ยังไม่ได้ตั้งค่า → บล็อกการส่ง
                isxf_log_error( 'Form submission blocked: CAPTCHA required but reCAPTCHA secret key is not configured' );
                return new \WP_Error( 'isxf_rejected', __( 'The CAPTCHA verification system is not ready. Please contact the site administrator.', 'insightx-form' ) );
            }
            if ( ! empty( $secret_key ) ) {
                $token = isset( $_POST['g-recaptcha-response'] ) ? sanitize_text_field( $_POST['g-recaptcha-response'] ) : '';
                if ( empty( $token ) ) {
                    return new \WP_Error( 'isxf_rejected', __( 'Please verify your identity with reCAPTCHA', 'insightx-form' ) );
                }
                $verify = wp_remote_post( 'https://www.google.com/recaptcha/api/siteverify', [
                    'body' => [ 'secret' => $secret_key, 'response' => $token, 'remoteip' => $user_ip ]
                ]);
                $verify_body = json_decode( wp_remote_retrieve_body( $verify ), true );
                if ( empty( $verify_body['success'] ) || ( isset( $verify_body['score'] ) && $verify_body['score'] < 0.5 ) ) {
                    $this->report_captcha_failure( 'google', $verify, $verify_body );
                    return new \WP_Error( 'isxf_rejected', __( 'reCAPTCHA verification failed. Please try again.', 'insightx-form' ) );
                }
            }
        } elseif ( $captcha_service === 'cloudflare' ) {
            $secret_key = get_option( 'isxf_turnstile_secret_key' );
            if ( empty( $secret_key ) && $captcha_required ) {
                // fail-close: บังคับใช้ CAPTCHA แต่ยังไม่ได้ตั้งค่า → บล็อกการส่ง
                isxf_log_error( 'Form submission blocked: CAPTCHA required but Turnstile secret key is not configured' );
                return new \WP_Error( 'isxf_rejected', __( 'The CAPTCHA verification system is not ready. Please contact the site administrator.', 'insightx-form' ) );
            }
            if ( ! empty( $secret_key ) ) {
                $token = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( $_POST['cf-turnstile-response'] ) : '';
                if ( empty( $token ) ) {
                    return new \WP_Error( 'isxf_rejected', __( 'Please verify your identity with Turnstile', 'insightx-form' ) );
                }
                $verify = wp_remote_post( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'body' => [ 'secret' => $secret_key, 'response' => $token, 'remoteip' => $user_ip ]
                ]);
                $verify_body = json_decode( wp_remote_retrieve_body( $verify ), true );
                if ( empty( $verify_body['success'] ) ) {
                    $this->report_captcha_failure( 'cloudflare', $verify, $verify_body );
                    return new \WP_Error( 'isxf_rejected', __( 'Turnstile verification failed. Please try again.', 'insightx-form' ) );
                }
            }
        }

        $limit_key = 'isxf_limit_' . md5($user_ip);
        if ( get_transient( $limit_key ) ) {
            return new \WP_Error( 'isxf_rejected', __( 'You are submitting too quickly. Please wait a moment.', 'insightx-form' ) );
        }

        $fields = get_post_meta( $form_id, '_isxf_form_fields', true );
        $entry_data = [];
        $customer_email = '';
        $uploads = [];

        if ( empty($fields) || ! is_array($fields) ) {
            return new \WP_Error( 'isxf_rejected', __( 'Form data not found.', 'insightx-form' ) );
        }

        // A ticked "anonymous" field drops the fields it lists and keeps the IP out of the record.
        $anonymous = false;
        $hidden    = [];
        foreach ( $fields as $field ) {
            if ( $field['type'] === 'anonymous' && ! empty( $_POST[ $field['name'] ] ) ) {
                $anonymous = true;
                $hidden    = array_merge( $hidden, Frontend::hidden_when_anonymous( $field ) );
            }
        }

        foreach ( $fields as $field ) {
            if ( $field['type'] === 'heading' ) continue;
            if ( in_array( $field['name'], $hidden, true ) ) {
                $entry_data[ $field['label'] ] = ''; // Whatever was sent, an anonymous entry must not hold it.
                continue;
            }

            if ( $field['type'] === 'file' ) {
                $upload = Files::check( $field );
                if ( is_wp_error( $upload ) ) {
                    return new \WP_Error( 'isxf_rejected', $upload->get_error_message() );
                }
                if ( ! $upload && $field['required'] === 'yes' ) {
                    /* translators: %s: field label. */
                    return new \WP_Error( 'isxf_rejected', sprintf( __( 'Please attach a file: %s', 'insightx-form' ), $field['label'] ) );
                }
                if ( $upload ) $uploads[] = $upload;
                $entry_data[$field['label']] = $upload ? $upload['name'] : '';
                continue;
            }

            $val = $_POST[$field['name']] ?? '';

            if ( $field['type'] === 'email' ) {
                $clean_val = sanitize_email($val);
                if ( !empty($clean_val) ) {
                    $customer_email = $clean_val;
                }
            } elseif ( $field['type'] === 'textarea' ) {
                $clean_val  = sanitize_textarea_field($val);
                $max_length = Frontend::max_length( $field );
                // Browsers count a line break as one character but send two (CRLF).
                if ( $max_length && mb_strlen( str_replace( "\r\n", "\n", $clean_val ) ) > $max_length ) {
                    /* translators: 1: field label, 2: maximum number of characters. */
                    return new \WP_Error( 'isxf_rejected', sprintf( __( '%1$s: please use no more than %2$d characters', 'insightx-form' ), $field['label'], $max_length ) );
                }
            } elseif ( in_array( $field['type'], [ 'consent', 'anonymous' ], true ) ) {
                $clean_val = $val ? __( 'Yes', 'insightx-form' ) : '';
            } else {
                $clean_val = is_array($val) ? implode(', ', array_map('sanitize_text_field', $val)) : sanitize_text_field($val);
            }

            if ( $field['required'] === 'yes' && empty($clean_val) ) {
                /* translators: %s: field label. */
                return new \WP_Error( 'isxf_rejected', sprintf( __( 'Please fill in: %s', 'insightx-form' ), $field['label'] ) );
            }

            $entry_data[$field['label']] = $clean_val;
        }

        $files = Files::store( $uploads );
        if ( is_wp_error( $files ) ) {
            return new \WP_Error( 'isxf_rejected', $files->get_error_message() );
        }

        if ( $anonymous ) $user_ip = ''; // Only the hashed rate-limit key below still depends on it.
        do_action( 'isxf_form_after_submission', $entry_data, $form_id, $user_ip, $files );
        set_transient( $limit_key, true, 30 );

        add_action( 'wp_mail_failed', [ $this, 'capture_mail_error' ] );
        $this->hook_smtp();

        $site_name = get_bloginfo( 'name' );
        $email_color = get_post_meta( $form_id, '_isxf_form_email_color', true );
        $customer_sent = false;
        $admin_sent = false;
        $error_message = '';
        $this->mail_errors = [];
        $this->mail_error_details = [];

        if ( ! empty( $customer_email ) && is_email( $customer_email ) ) {
            $email_type = get_post_meta( $form_id, '_isxf_form_email_type', true );

            if ( $email_type === 'inquiry' ) {
                /* translators: %s: site name. */
                $email_subject = sprintf( __( 'We have received your message - %s', 'insightx-form' ), $site_name );
                $email_body = $this->get_general_inquiry_email_template( $entry_data, $email_color );
            } elseif ( $email_type === 'custom' ) {
                $raw_subject = get_post_meta( $form_id, '_isxf_form_email_subject', true );
                $raw_body    = get_post_meta( $form_id, '_isxf_form_email_body', true );
                $email_subject = $this->process_merge_tags( $raw_subject ?: __( 'Thank you for contacting us - {site_name}', 'insightx-form' ), $entry_data, $form_id );
                $processed_body = $this->process_merge_tags( $raw_body ?: '{all_fields}', $entry_data, $form_id );
                $email_body = $this->wrap_in_email_layout( $processed_body, $form_id, $email_color );
            } else {
                /* translators: %s: site name. */
                $email_subject = sprintf( __( 'Room booking confirmation - %s', 'insightx-form' ), $site_name );
                $email_body = $this->get_hotel_booking_email_template( $entry_data, $email_color );
            }

            $headers = [ 'Content-Type: text/html; charset=UTF-8' ];
            $customer_sent = wp_mail( $customer_email, $email_subject, $email_body, $headers );
        } else {
            $error_message = __( 'Customer email not found.', 'insightx-form' );
        }

        // A recipient set on the form itself is notified even when the site-wide notification is off.
        $form_email = get_post_meta( $form_id, '_isxf_form_notify_email', true );
        if ( $form_email || get_option( 'isxf_admin_notify_enable' ) === 'yes' ) {
            $admin_email = $form_email ? $form_email : get_option( 'isxf_admin_notify_email' );
            if ( empty( $admin_email ) ) {
                $admin_email = get_option( 'admin_email' );
            }

            $form_title = get_the_title( $form_id );
            /* translators: 1: form title, 2: site name. */
            $admin_subject = sprintf( __( '[Submission] %1$s - from %2$s', 'insightx-form' ), $form_title, $site_name );
            $admin_body = $this->get_admin_notification_template( $entry_data, $form_title, $user_ip, $email_color );

            $admin_headers = [ 'Content-Type: text/html; charset=UTF-8' ];

            if ( ! empty( $customer_email ) && is_email( $customer_email ) ) {
                $admin_headers[] = 'Reply-To: ' . $customer_email;
            }

            $admin_sent = wp_mail( $admin_email, $admin_subject, $admin_body, $admin_headers, Files::attachments( $files ) );
        }

        $this->unhook_smtp();
        remove_action( 'wp_mail_failed', [ $this, 'capture_mail_error' ] );

        if ( $customer_sent || $admin_sent ) {
            $msg = __( 'Submission successful!', 'insightx-form' );
            /* translators: %s: customer email address. */
            if ( $customer_sent ) $msg = sprintf( __( 'Submission successful! A confirmation email has been sent to %s', 'insightx-form' ), $customer_email );
            return $msg;
        } else {
            if ( ! empty( $this->mail_errors ) ) {
                // Public endpoint: SMTP errors carry the admin address, so they only go to the log.
                isxf_log_error( 'Email failed for form #' . $form_id . ': ' . implode( '; ', $this->mail_error_details ) );
                return new \WP_Error( 'isxf_rejected', __( 'Your data has been saved, but the email could not be sent.', 'insightx-form' ) );
            } else {
                return __( 'Your data has been saved successfully.', 'insightx-form' );
            }
        }
    }

    /**
     * Record why a CAPTCHA check failed. The visitor still gets the generic
     * message; the reason (e.g. timeout-or-duplicate, invalid-input-secret,
     * or the server not reaching the provider) goes to the debug log and the
     * isxf_captcha_failed action.
     *
     * @param string         $service 'google' | 'cloudflare'.
     * @param array|WP_Error $verify  wp_remote_post() result.
     * @param array|null     $body    Decoded siteverify response.
     */
    private function report_captcha_failure( $service, $verify, $body ) {
        if ( is_wp_error( $verify ) ) {
            $codes = [ 'http-request-failed: ' . $verify->get_error_message() ];
        } elseif ( ! is_array( $body ) ) {
            $codes = [ 'bad-response: HTTP ' . wp_remote_retrieve_response_code( $verify ) ];
        } else {
            $codes = ! empty( $body['error-codes'] ) ? (array) $body['error-codes'] : [];
            if ( isset( $body['score'] ) ) {
                $codes[] = 'score: ' . $body['score'];
            }
        }
        isxf_log_error( sprintf( 'CAPTCHA (%s) verification failed: %s', $service, $codes ? implode( ', ', $codes ) : 'no error code' ) );
        do_action( 'isxf_captcha_failed', $service, $codes );
    }
}
