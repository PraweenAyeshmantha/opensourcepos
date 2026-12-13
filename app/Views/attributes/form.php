<?php
/**
 * @var string $definition_id
 * @var object $definition_info
 * @var array $definition_group
 * @var array $definition_flags
 * @var array $selected_definition_flags
 * @var string $controller_name
 * @var array $definition_values
 */
?>

<div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
<ul id="error_message_box" class="error_message_box"></ul>

<?= form_open("attributes/saveDefinition/$definition_id", ['id' => 'attribute_form', 'class' => 'form-horizontal']) ?>
    <fieldset id="attribute_basic_info">

        <div class="form-group form-group-sm">
            <?= form_label(lang('Attributes.definition_name'), 'definition_name', ['class' => 'control-label col-xs-3 text-danger required']) ?>
            <div class="col-xs-8">
                <?= form_input([
                    'name'  => 'definition_name',
                    'id'    => 'definition_name',
                    'class' => 'form-control input-sm',
                    'value' => $definition_info->definition_name
                ]) ?>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Attributes.definition_type'), 'definition_type', ['class' => 'control-label col-xs-3 text-danger required']) ?>
            <div class="col-xs-8">
                <?= form_dropdown('definition_type', DEFINITION_TYPES, array_search($definition_info->definition_type, DEFINITION_TYPES), 'id="definition_type" class="form-control"') ?>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label(lang('Attributes.definition_group'), 'definition_group', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_dropdown(
                    'definition_group',
                    $definition_group,
                    $definition_info->definition_fk,
                    'id="definition_group" class="form-control" ' . (empty($definition_group) ? 'disabled="disabled"' : '')
                ) ?>
            </div>
        </div>

        <div class="form-group form-group-sm hidden">
            <?= form_label(lang('Attributes.definition_flags'), 'definition_flags', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <div class="input-group">
                    <?= form_multiselect('definition_flags[]', $definition_flags, array_keys($selected_definition_flags), [
                        'id'                        => 'definition_flags',
                        'class'                     => 'selectpicker show-menu-arrow',
                        'data-none-selected-text'   => lang('Common.none_selected_text'),
                        'data-selected-text-format' => 'count > 1',
                        'data-style'                => 'btn-default btn-sm',
                        'data-width'                => 'fit'
                    ]) ?>
                </div>
            </div>
        </div>

        <div class="form-group form-group-sm hidden">
            <?= form_label(lang('Attributes.definition_unit'), 'definition_units', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <div class="input-group">
                    <?= form_input([
                        'name'  => 'definition_unit',
                        'value' => $definition_info->definition_unit,
                        'class' => 'form-control input-sm',
                        'id'    => 'definition_unit'
                    ]) ?>
                </div>
            </div>
        </div>

        <div class="form-group form-group-sm hidden">
            <?= form_label(lang('Attributes.definition_values'), 'definition_value', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <div class="input-group">
                    <?= form_input(['name' => 'definition_value', 'class' => 'form-control input-sm', 'id' => 'definition_value']) ?>
                    <span id="add_attribute_value" class="input-group-addon input-sm btn btn-default">
                        <span class="glyphicon glyphicon-plus-sign"></span>
                    </span>
                </div>
            </div>
        </div>

        <div class="form-group form-group-sm hidden">
            <?= form_label('&nbsp;', 'definition_list_group', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <ul id="definition_list_group" class="list-group"></ul>
            </div>
        </div>

    </fieldset>
<?= form_close() ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {
        const values = [];
        const definition_id = <?= esc($definition_id, 'js') ?>;
        const is_new = definition_id == 0;

        const disable_definition_types = function() {
            const definition_type = $("#definition_type option:selected").text();

            if (definition_type == "DATE" || (definition_type == "GROUP" && !is_new) || definition_type == "DECIMAL") {
                $('#definition_type').prop("disabled", true);
            } else if (definition_type == "DROPDOWN" || definition_type == "CHECKBOX") {
                $("#definition_type option:contains('GROUP')").hide();
                $("#definition_type option:contains('DATE')").hide();
                $("#definition_type option:contains('DECIMAL')").hide();
            } else {
                $("#definition_type option:contains('GROUP')").hide();
            }
        }
        disable_definition_types();

        const disable_category_dropdown = function() {
            if (definition_id == -1) {
                $('#definition_name').prop("disabled", true);
                $('#definition_type').prop("disabled", true);
                $('#definition_group').parents('.form-group').toggleClass("hidden", true);
                $('#definition_flags').parents('.form-group').toggleClass('hidden', true);
            }
        }
        disable_category_dropdown();

        const show_hide_fields = function(event) {
            const is_dropdown = $('#definition_type').val() !== '1';
            const is_decimal = $('#definition_type').val() !== '2';
            const is_no_group = $('#definition_type').val() !== '0';
            const is_category_dropdown = definition_id == -1;

            $('#definition_value, #definition_list_group').parents('.form-group').toggleClass('hidden', is_dropdown);
            $('#definition_unit').parents('.form-group').toggleClass('hidden', is_decimal);

            // Appropriately show definition flags if not category_dropdown
            if (definition_id != -1) {
                $('#definition_flags').parents('.form-group').toggleClass('hidden', !is_no_group);
            }
        };

        $('#definition_type').change(show_hide_fields);
        show_hide_fields();

        $('.selectpicker').each(function() {
            const $selectpicker = $(this);
            $.fn.selectpicker.call($selectpicker, $selectpicker.data());
        });

        // Type as picker tiles and flags as chips. The original controls stay in the form, hidden, and carry the values.
        const typeHints = {
            GROUP: <?= json_encode(lang('Attributes.type_hint_group')) ?>,
            DROPDOWN: <?= json_encode(lang('Attributes.type_hint_dropdown')) ?>,
            DECIMAL: <?= json_encode(lang('Attributes.type_hint_decimal')) ?>,
            TEXT: <?= json_encode(lang('Attributes.type_hint_text')) ?>,
            DATE: <?= json_encode(lang('Attributes.type_hint_date')) ?>,
            CHECKBOX: <?= json_encode(lang('Attributes.type_hint_checkbox')) ?>
        };
        const $definitionType = $('#definition_type');
        const $typeTiles = $('<div class="pl-types" role="radiogroup"></div>')
            .attr('aria-label', $('label[for="definition_type"]').text());
        const renderTypeTiles = function() {
            $typeTiles.empty();
            $('option', $definitionType).each(function() {
                const $option = $(this);
                if ($option.css('display') === 'none') {
                    return;
                }
                $('<button type="button" class="pl-type" role="radio"></button>')
                    .val($option.val())
                    .attr('aria-checked', String($option.val() === $definitionType.val()))
                    .prop('disabled', $definitionType.prop('disabled'))
                    .append($('<b>').text($option.text()), $('<span>').text(typeHints[$option.text()] || ''))
                    .appendTo($typeTiles);
            });
        };
        $typeTiles.on('click', 'button', function() {
            $definitionType.val($(this).val()).trigger('change');
            renderTypeTiles();
        });
        $definitionType.after($typeTiles);
        renderTypeTiles();

        const $definitionFlags = $('#definition_flags');
        const $flagChips = $('<div class="pl-flag-chips"></div>');
        $('option', $definitionFlags).each(function() {
            const $option = $(this);
            $('<button type="button" class="pl-chip"></button>')
                .text($option.text())
                .attr('aria-pressed', String($option.prop('selected')))
                .on('click', function() {
                    const selected = !$option.prop('selected');
                    $option.prop('selected', selected);
                    $(this).attr('aria-pressed', String(selected));
                    $definitionFlags.selectpicker('refresh');
                })
                .appendTo($flagChips);
        });
        $definitionFlags.closest('.input-group').after($flagChips);

        <?= view('partial/modern_dialog', ['formId' => 'attribute_form']) ?>

        const remove_attribute_value = function() {
            const value = $(this).parents("li").text();

            if (is_new) {
                values.splice($.inArray(value, values), 1);
            } else {
                $.post('<?= esc("$controller_name/DeleteDropdownAttributeValue/") ?>', {
                    definition_id: definition_id,
                    attribute_value: value
                });
            }
            $(this).parents("li").remove();
        };

        const add_attribute_value = function(value) {
            const is_event = typeof(value) !== 'string';

            if ($("#definition_value").val().match(/(\||_)/g) != null) {
                return;
            }

            if (is_event) {
                value = $('#definition_value').val();

                if (!value) {
                    return;
                }

                if (is_new) {
                    values.push(value);
                } else {
                    $.post('<?= "attributes/saveAttributeValue/" ?>', {
                        definition_id: definition_id,
                        attribute_value: value
                    });
                }
            }

            $('#definition_list_group').append('<li class="list-group-item">' + DOMPurify.sanitize(value) + '<a href="javascript:void(0);"><span class="glyphicon glyphicon-trash pull-right"></span></a></li>')
                .find(':last-child a').click(remove_attribute_value);
            $('#definition_value').val('');
        };

        $('#add_attribute_value').click(add_attribute_value);

        $('#definition_value').keypress(function(e) {
            if (e.which == 13) {
                add_attribute_value();
                return false;
            }
        });

        const definition_values = <?= json_encode(array_map('esc', array_values($definition_values))) ?>;
        $.each(definition_values, function(index, element) {
            add_attribute_value(element);
        });

        $.validator.addMethod('valid_chars', function(value, element) {
            return value.match(/(\||_)/g) == null;
        }, "<?= lang('Attributes.attribute_value_invalid_chars') ?>");

        $('form').bind('submit', function() {
            $(this).find(':input').prop('disabled', false);
        });

        $('#attribute_form').validate($.extend({
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    beforeSerialize: function($form, options) {
                        is_new && $('<input>').attr({
                            id: 'definition_values',
                            type: 'hidden',
                            name: 'definition_values',
                            value: JSON.stringify(values)
                        }).appendTo($form);
                    },
                    success: function(response) {
                        dialog_support.hide();
                        table_support.handle_submit('<?= esc($controller_name) ?>', response);
                    },
                    dataType: 'json'
                });
            },
            rules: {
                definition_name: 'required',
                definition_value: 'valid_chars',
                definition_type: 'required'
            },
            messages: {
                definition_name: "<?= lang('Attributes.definition_name_required') ?>",
                definition_type: "<?= lang('Attributes.definition_type_required') ?>"
            }
        }, form_support.error));
    });
</script>
