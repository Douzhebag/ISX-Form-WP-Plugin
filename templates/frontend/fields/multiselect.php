<?php
/**
 * Field partial: multiselect (dropdown that opens a vertical checkbox list).
 *
 * Built on native <details>/<summary>; the checkboxes post as name[] exactly
 * like the 'checkbox' type, so the server side needs no special handling.
 * isxf-frontend.js updates the summary text and closes on outside click / Esc.
 *
 * @var array  $f             Field definition.
 * @var array  $options_array Parsed choice options.
 * @var string $error_id      Id of the group inline error element (aria-describedby).
 * @var bool   $is_required   Whether the field is required.
 */
?>
<?php
    $placeholder = ! empty( $f['placeholder'] ) ? $f['placeholder'] : __( 'Select all that apply', 'insightx-form' );
    $options_array = array_filter( $options_array, 'strlen' );
?>
                                    <details class="isxf-multiselect" data-placeholder="<?php echo esc_attr( $placeholder ); ?>">
                                        <summary class="isxf-multiselect-summary"><span class="isxf-multiselect-text"><?php echo esc_html( $placeholder ); ?></span></summary>
                                        <div class="isxf-multiselect-panel">
                                            <?php if ( empty( $options_array ) ) : ?>
                                                <span style="color:red; font-size:12px;">(<?php esc_html_e( 'No options have been configured by the admin yet', 'insightx-form' ); ?>)</span>
                                            <?php else : ?>
                                                <div class="isxf-multiselect-options">
                                                    <?php foreach ( $options_array as $opt ) : ?>
                                                        <label>
                                                            <input type="checkbox" name="<?php echo esc_attr( $f['name'] ); ?>[]" value="<?php echo esc_attr( $opt ); ?>"<?php if ( $is_required ) echo ' aria-required="true"'; ?> aria-describedby="<?php echo esc_attr( $error_id ); ?>">
                                                            <?php echo esc_html( $opt ); ?>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </details>
