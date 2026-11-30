<script>
$(function () {
    const endpoint = '/api/u5gwan/service/';
    const dialog = $('#u5g-device-dialog');
    const form = $('#frm_u5g-device-dialog');
    const field = name => $('#u5g-' + name);
    const page = $('#u5g-settings');
    const status = $('#u5g-result');
    const modalError = $('#u5g-dialog-error');
    const save = $('#btn_u5g-device-dialog_save');
    const advanced = $('#show_advanced_u5g-device-dialog');
    let settings = {};
    let editing = false;
    let pending = false;
    let suggestions = [];

    function notify(target, message) {
        target.text(message || '').toggleClass('hidden', !message);
    }

    function controls() {
        const row = settings.row;
        field('service').prop('checked', Boolean(settings.enabled));
        $('#u5g-devices').toggleClass('hidden', !settings.enabled && !row);
        $('#u5g-device-row').toggleClass('hidden', !row);
        $('#u5g-empty').toggleClass('hidden', Boolean(row));
        field('add').prop('disabled', pending || !settings.enabled || Boolean(row));
        field('delete').prop('disabled', pending || !row || !field('select').is(':checked'));
        field('apply').prop('disabled', pending || !settings.enabled || !row?.enabled);
        field('service').prop('disabled', pending || !Object.hasOwn(settings, 'enabled'));
        field('enabled').prop('disabled', pending);
        field('edit').prop('disabled', pending);
        if (row) {
            field('wan').text(row.wan);
            field('address').text(row.modem);
            field('status').text(row.status);
            field('enabled').prop('checked', row.enabled);
        }
    }

    function load(done) {
        $.getJSON(endpoint + 'get').done(function (response) {
            settings = response;
            if (!settings.row) {
                field('select').prop('checked', false);
            }
        }).fail(function () {
            notify(status, page.data('failed'));
        }).always(function () {
            pending = false;
            controls();
            if (done) {
                done();
            }
        });
    }

    function request(action, data, done) {
        pending = true;
        controls();
        ajaxCall(endpoint + action, data, function (response) {
            load(function () {
                done(response || {status: 'failed'});
            });
        });
    }

    function run(action, data) {
        notify(status, '');
        request(action, data, function (response) {
            notify(status, response.status === 'ok' ? '' : (response.message || page.data('failed')));
        });
    }

    function onLink(address, interfaceId) {
        function number(value) {
            const parts = String(value).split('.');
            return parts.length === 4 && parts.every(part => /^\d{1,3}$/.test(part) && Number(part) < 256) ?
                parts.reduce((sum, part) => sum * 256 + Number(part), 0) : NaN;
        }
        const ip = number(address);
        const networks = interfaceId ? (settings.networks[interfaceId] || []) : Object.values(settings.networks || {}).flat();
        return networks.some(function (network) {
            const size = 2 ** (32 - Number(network.subnetbits));
            return Math.floor(ip / size) === Math.floor(number(network.ipaddr) / size);
        });
    }

    field('description').attr({maxlength: 29, spellcheck: 'false'});
    field('name4').add(field('name6')).attr({maxlength: 32, spellcheck: 'false'});
    // Anchor the picker outside the modal body's scroll container.
    dialog.find('.modal-body').css('position', 'static');
    field('modem').attr({autocomplete: 'off', spellcheck: 'false'}).css('position', 'relative').on('keydown', function (event) {
        if (event.key === 'Tab') {
            $(this).typeahead('hide');
        }
    }).typeahead({
        appendTo: dialog.find('.modal-content'),
        autoSelect: false,
        minLength: 1,
        showHintOnFocus: true,
        source: function (query, process) {
            process(editing ? [] : suggestions.filter(item => !item.expire || Number(item.expire) > Date.now() / 1000));
        },
        displayText: item => [item.address, item.hostname, item.hwaddr].filter(Boolean).join(' · '),
        updater: item => item.address
    }).on('input', function () {
        $(this).typeahead('lookup');
    });

    function loadSuggestions() {
        const found = new Map();
        suggestions = [];
        const input = field('modem');
        function add(item, interfaceId) {
            if (onLink(item.address, interfaceId) && (!item.expire || Number(item.expire) > Date.now() / 1000)) {
                found.set(item.address, found.get(item.address) || item);
                suggestions = [...found.values()];
            }
        }
        function refresh() {
            if (input.is(':focus') && !editing) {
                input.typeahead('lookup');
            }
        }
        ['/api/dnsmasq/leases/search/', '/api/kea/leases4/search/'].forEach(function (url) {
            ajaxCall(url, {selected_protocol: 'ipv4', rowCount: -1}, function (response) {
                (response.rows || []).forEach(function (lease) {
                    if (lease.state === undefined || Number(lease.state) === 0) {
                        add(lease, lease.if_name);
                    }
                });
                refresh();
            });
        });
        ajaxCall('/api/dnsmasq/settings/search_host/', {rowCount: -1}, function (response) {
            (response.rows || []).forEach(function (host) {
                const interfaces = String(host.interface || '').split(',');
                String(host.ip || '').split(',').map(value => value.trim()).forEach(function (address) {
                    if (!host.interface || interfaces.some(id => onLink(address, id))) {
                        add({address, hostname: host.host, hwaddr: host.hwaddr});
                    }
                });
            });
            refresh();
        });
    }

    function natError() {
        return !editing && field('nat').is(':checked') ?
            settings[field('ipv6').is(':checked') ? 'nat6Error' : 'nat4Error'] : '';
    }

    function dialogState() {
        const expanded = advanced.hasClass('fa-toggle-on');
        const ipv6 = editing ? settings.row?.ipv6 : field('ipv6').is(':checked');
        field('monitor6').closest('tr').toggle(expanded && ipv6);
        field('name6').closest('tr').toggle(expanded && ipv6 && !editing);
        ['description', 'ipv6', 'nat', 'name4'].forEach(function (name) {
            field(name).closest('tr').toggle(expanded && !editing);
        });
        const error = natError();
        notify($('#u5g-nat-error'), expanded ? '' : error);
        $('#help_block_u5g-nat').text(expanded ? error : '');
        field('nat').toggleClass('has-error', Boolean(error));
    }

    function openDevice(edit) {
        editing = edit;
        form[0].reset();
        field('modem').typeahead('hide').val(edit ? settings.row.modem : '').prop('readonly', edit);
        suggestions = [];
        ['ipv6', 'nat'].forEach(name => field(name).prop('checked', true));
        ['monitor4', 'monitor6'].forEach(function (name, index) {
            field(name).val(edit ? settings.row.gateways[index ? 6 : 4]?.monitor || '' : '');
        });
        notify(modalError, '');
        clearFormValidation(form.attr('id'));
        dialog.find('.modal-title').text(page.data(edit ? 'edit-title' : 'add-title'));
        dialog.find('.model-header-icon').toggleClass('fa-plus', !edit).toggleClass('fa-pencil', edit);
        if (advanced.hasClass('fa-toggle-on') !== edit) {
            advanced.trigger('click');
        }
        dialogState();
        dialog.modal('show');
        if (!edit) {
            loadSuggestions();
        }
    }

    function saveDevice() {
        if (pending) {
            return;
        }
        if (natError()) {
            if (!advanced.hasClass('fa-toggle-on')) {
                advanced.trigger('click');
            }
            field('nat').focus();
            return;
        }
        const data = {monitor4: field('monitor4').val().trim()};
        if (editing ? settings.row.ipv6 : field('ipv6').is(':checked')) {
            data.monitor6 = field('monitor6').val().trim();
        }
        if (!editing) {
            ['modem', 'description', 'name4', 'name6'].forEach(name => data[name] = field(name).val().trim());
            ['ipv6', 'nat'].forEach(name => data[name] = field(name).is(':checked') ? '1' : '0');
        }
        notify(modalError, '');
        notify(status, '');
        clearFormValidation(form.attr('id'));
        save.prop('disabled', true);
        request(editing ? 'update' : 'create', data, function (response) {
            save.prop('disabled', false);
            if (response.status === 'ok') {
                dialog.modal('hide');
            } else {
                if (response.field && response.message) {
                    const input = field(response.field);
                    if (input.closest('[data-advanced="true"]').length && !advanced.hasClass('fa-toggle-on')) {
                        advanced.trigger('click');
                    }
                    handleFormValidation(form.attr('id'), {[input.attr('id')]: response.message});
                    input.focus();
                } else {
                    notify(modalError, response.message || page.data('failed'));
                }
            }
        });
    }

    field('service').on('change', function () { run('setService', {enabled: this.checked ? '1' : '0'}); });
    field('enabled').on('change', function () { run('setEnabled', {enabled: this.checked ? '1' : '0'}); });
    field('select').on('change', controls);
    field('add').on('click', function () { openDevice(false); });
    field('edit').on('click', function () { openDevice(true); });
    field('apply').on('click', function () { run('apply', {}); });
    field('delete').on('click', function () {
        BootstrapDialog.confirm({
            type: BootstrapDialog.TYPE_DEFAULT,
            title: page.data('delete-title'),
            message: page.data('delete-message'),
            btnCancelLabel: page.data('cancel'),
            btnOKLabel: page.data('confirm'),
            callback: confirmed => { if (confirmed) run('delete', {}); }
        });
    });
    field('ipv6').add(field('nat')).on('change', dialogState);
    advanced.on('click', () => setTimeout(dialogState, 0));
    save.on('click', saveDevice);
    form.on('submit', function (event) {
        event.preventDefault();
        saveDevice();
    });
    dialog.on('shown.bs.modal', function () { field(editing ? 'monitor4' : 'modem').focus(); });
    dialog.on('hide.bs.modal', function () { field('modem').typeahead('hide'); });
    dialog.find('.modal-body').prepend(modalError, $('#u5g-nat-error'));
    load();
});
</script>

<div id="u5g-settings"
     data-failed="{{ lang._('Could not apply the 5G WAN settings.') }}"
     data-add-title="{{ lang._('Add device') }}"
     data-edit-title="{{ lang._('Edit device') }}"
     data-delete-title="{{ lang._('Delete device') }}"
     data-delete-message="{{ lang._('Delete this device and its managed interface, gateways, and NAT rules?') }}"
     data-cancel="{{ lang._('Cancel') }}"
     data-confirm="{{ lang._('Delete') }}">
    <div class="content-box">
        <table class="table table-striped table-condensed">
            <tbody>
                <tr>
                    <td class="col-sm-4">
                        <a id="help_for_u5g-service" class="showhelp" href="#"><i class="fa fa-info-circle"></i></a>
                        <label for="u5g-service">{{ lang._('Enable UniFi 5G WAN') }}</label>
                    </td>
                    <td>
                        <input type="checkbox" id="u5g-service" disabled>
                        <div class="hidden" data-for="help_for_u5g-service">
                            {{ lang._('Pauses all devices when cleared and keeps their settings.') }}
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
    <div id="u5g-devices" class="content-box hidden">
        <div class="table-responsive">
            <table class="table table-condensed table-hover table-striped">
                <thead>
                    <tr>
                        <th></th>
                        <th>{{ lang._('Enabled') }}</th>
                        <th>{{ lang._('WAN') }}</th>
                        <th>{{ lang._('Modem IPv4') }}</th>
                        <th>{{ lang._('Status') }}</th>
                        <th>{{ lang._('Commands') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr id="u5g-empty"><td colspan="6" class="text-center text-muted">{{ lang._('No devices') }}</td></tr>
                    <tr id="u5g-device-row" class="hidden">
                        <td><input type="checkbox" id="u5g-select" aria-label="{{ lang._('Select device') }}"></td>
                        <td><input type="checkbox" id="u5g-enabled" aria-label="{{ lang._('Enable device') }}"></td>
                        <td id="u5g-wan"></td>
                        <td id="u5g-address"></td>
                        <td id="u5g-status"></td>
                        <td>
                            <button type="button" class="btn btn-xs btn-default" id="u5g-edit"
                                    title="{{ lang._('Edit device') }}" aria-label="{{ lang._('Edit device') }}">
                                <i class="fa fa-fw fa-pencil"></i>
                            </button>
                        </td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr><td colspan="6" class="text-right">
                        <button type="button" class="btn btn-xs btn-primary" id="u5g-add" disabled
                                title="{{ lang._('Add device') }}" aria-label="{{ lang._('Add device') }}">
                            <i class="fa fa-fw fa-plus"></i>
                        </button>
                        <button type="button" class="btn btn-xs btn-default" id="u5g-delete" disabled
                                title="{{ lang._('Delete selected device') }}" aria-label="{{ lang._('Delete selected device') }}">
                            <i class="fa fa-fw fa-trash-o"></i>
                        </button>
                    </td></tr>
                </tfoot>
            </table>
        </div>
    </div>
    <section class="grid-bottom-reserve">
        <div class="alert content-box">
            <div id="u5g-result" class="alert alert-danger hidden" role="alert"></div>
            <button type="button" id="u5g-apply" class="btn btn-primary" disabled>{{ lang._('Apply') }}</button>
        </div>
    </section>
</div>

<div id="u5g-dialog-error" class="alert alert-danger hidden" role="alert"></div>
<div id="u5g-nat-error" class="alert alert-warning hidden" role="status"></div>
{{ partial('layout_partials/base_dialog', ['fields':setupForm, 'id':'u5g-device-dialog', 'label':lang._('Add device')]) }}
