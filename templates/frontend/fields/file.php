<?php
/**
 * Field partial: file upload (one file).
 *
 * @var array  $f           Field definition.
 * @var string $field_id    Unique input id (label[for] target).
 * @var string $error_id    Id of the inline error element (aria-describedby).
 * @var bool   $is_required Whether the field is required.
 */
$extensions = \ISXF\Files::extensions( $f );
?>
                                    <input type="file" id="<?php echo esc_attr($field_id); ?>" name="<?php echo esc_attr($f['name']); ?>" accept="<?php echo esc_attr( '.' . implode( ',.', $extensions ) ); ?>"<?php if ( $is_required ) echo ' aria-required="true"'; ?> aria-describedby="<?php echo esc_attr( $field_id . '-hint ' . $error_id ); ?>">
                                    <p class="isxf-file-hint" id="<?php echo esc_attr( $field_id . '-hint' ); ?>"><?php
                                        /* translators: 1: list of accepted file types, 2: size such as "10 MB". */
                                        echo esc_html( sprintf( __( '%1$s files, up to %2$s in total', 'insightx-form' ), strtoupper( implode( ', ', $extensions ) ), size_format( \ISXF\Files::MAX_TOTAL_BYTES ) ) );
                                    ?></p>
