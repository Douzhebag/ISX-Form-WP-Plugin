<?php
/**
 * Field partial: one checkbox whose label is the text next to it (consent, anonymous).
 *
 * @var array  $f           Field definition.
 * @var string $field_id    Unique input id.
 * @var string $error_id    Id of the linked inline error element.
 * @var bool   $is_required Whether the field is required.
 *
 * An anonymous field lists, in data-optional, the fields it makes optional.
 */
?>
<label class="isxf-single-check" for="<?php echo esc_attr( $field_id ); ?>">
                                    <input type="checkbox" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $f['name'] ); ?>" value="1"<?php if ( $f['type'] === 'anonymous' ) echo ' data-optional="' . esc_attr( implode( ' ', \ISXF\Frontend::optional_when_anonymous( $f ) ) ) . '"'; ?><?php if ( $is_required ) echo ' aria-required="true"'; ?> aria-describedby="<?php echo esc_attr( $error_id ); ?>">
                                    <span class="isxf-field-label"><?php echo esc_html( $f['label'] ); ?><?php if ( $is_required ) echo ' <span class="isxf-req-mark">*</span>'; ?></span>
                                </label>
