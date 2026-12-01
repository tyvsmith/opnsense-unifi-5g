<script>
$(function () {
    const endpoint = '/api/u5gwan/service/';
    const dialog = $('#u5g-device-dialog');
    const form = $('#frm_u5g-device-dialog');
    const field = name => $('#u5g-' + name);
    const page = $('#u5g-settings');
    const status = $('#u5g-result');
    const modalError = $('#u5g-dialog-error');
    const misconfigured = $('#u5g-dialog-misconfigured');
    const save = $('#btn_u5g-device-dialog_save');
    const advanced = $('#show_advanced_u5g-device-dialog');
    let settings = {};
    const generalAdvanced = field('general-advanced');
    const deviceRows = field('device-rows');
    const deviceTemplate = field('device-template')[0];
    let editing = null;
    let pending = false;
    let suggestions = [];

    function notify(target, message) {
        target.text(message || '').toggleClass('hidden', !message);
    }

    function controls() {
        const rows = settings.rows || [];
        field('service').prop('checked', Boolean(settings.enabled));
        field('multiple').prop('checked', Boolean(settings.allowMultiple))
            .prop('disabled', pending || !Object.hasOwn(settings, 'enabled'));
        field('devices').toggleClass('hidden', !settings.enabled && !rows.length);
        field('empty').toggleClass('hidden', Boolean(rows.length));
        field('add').prop('disabled', pending || !settings.enabled || rows.length >= (settings.allowMultiple ? 2 : 1));
        field('delete').prop('disabled', pending || deviceRows.find('.u5g-select:checked').length !== 1);
        const changed = Boolean(settings.pendingApply);
        const apply = field('apply').prop('disabled', pending || (!changed && (!settings.enabled || !rows.some(row => row.enabled))));
        apply.closest('.alert').toggleClass('alert-info', changed).toggleClass('content-box', !changed);
        field('apply-message').toggleClass('hidden', !changed);
        field('service').prop('disabled', pending || !Object.hasOwn(settings, 'enabled'));
        deviceRows.find('button, input').prop('disabled', pending);
    }

    function renderDevices() {
        const selected = deviceRows.find('.u5g-select:checked').closest('tr').attr('data-id');
        deviceRows.find('tr[data-id]').remove();
        for (const row of settings.rows || []) {
            const element = $(deviceTemplate.content.firstElementChild.cloneNode(true));
            element.attr('data-id', row.id).toggleClass('row-disabled', !row.enabled);
            element.find('.u5g-select').prop('checked', row.id === selected);
            element.find('.u5g-wan').text(row.wan);
            element.find('.u5g-address').text(row.modem);
            element.find('.u5g-status').text(row.status).attr('title', row.statusDetail)
                .toggleClass('text-danger', row.misconfigured);
            element.find('.u5g-repair').toggleClass('hidden', !row.misconfigured);
            element.find('.u5g-enabled').attr('aria-checked', String(row.enabled))
                .attr('title', page.data(row.enabled ? 'enabled' : 'disabled')).find('i')
                .toggleClass('fa-check-square-o', row.enabled).toggleClass('fa-square-o text-muted', !row.enabled);
            deviceRows.append(element);
        }
    }

    function load(done) {
        $.getJSON(endpoint + 'get').done(function (response) {
            settings = response;
            renderDevices();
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

    function confirmDelete(id) {
        BootstrapDialog.confirm({
            type: BootstrapDialog.TYPE_DEFAULT,
            title: page.data('delete-title'),
            message: page.data('delete-message'),
            btnCancelLabel: page.data('cancel'),
            btnOKLabel: page.data('confirm'),
            callback: confirmed => { if (confirmed) run('delete', {id}); }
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
            process(suggestions.filter(item => !item.expire || Number(item.expire) > Date.now() / 1000));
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
            if (input.is(':focus')) {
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
        return field('nat').is(':checked') ?
            settings[field('ipv6').is(':checked') ? 'nat6Error' : 'nat4Error'] : '';
    }

    function loadMonitor(family, gateway) {
        const name = 'monitor' + family;
        const choices = settings.publicMonitors[family];
        const address = gateway?.monitor || '';
        const automatic = !address || gateway.automatic;
        const group = $('<optgroup>').attr('label', page.data('public-dns'));
        choices.forEach(ip => group.append(new Option(ip, ip)));
        field(name).val(address);
        field(name + '-mode').empty().append(
            new Option(page.data('automatic'), 'auto'),
            new Option(page.data('single-host'), 'single'),
            group
        ).val(automatic ? 'auto' : choices.includes(address) ? address : 'single')
            .data('automatic-address', automatic ? address : '').selectpicker('refresh');
    }

    function dialogState() {
        const expanded = advanced.hasClass('fa-toggle-on');
        const ipv6 = field('ipv6').is(':checked');
        const manual = field('tunnelMode').val() === 'manual';
        ['tunnelLocal', 'tunnelPeer'].forEach(name => field(name).closest('tr').toggle(expanded && manual));
        [4, 6].forEach(function (family) {
            const name = 'monitor' + family;
            const mode = field(name + '-mode');
            const visible = expanded && (family === 4 || ipv6);
            mode.closest('tr').toggle(visible);
            field(name).closest('tr').toggle(visible && mode.val() === 'single');
        });
        ['description', 'ipv6', 'nat', 'tunnelMode'].forEach(function (name) {
            field(name).closest('tr').toggle(expanded);
        });
        const error = natError();
        notify($('#u5g-nat-error'), expanded ? '' : error);
        $('#help_block_u5g-nat').text(expanded ? error : '');
        field('nat').toggleClass('has-error', Boolean(error));
    }

    function openDevice(row) {
        editing = row;
        const edit = Boolean(row);
        const label = page.data(row?.repairOnSave ? 'save-repair' : 'save');
        save.contents().filter((_, node) => node.nodeType === Node.TEXT_NODE).first()
            .replaceWith(document.createTextNode(label + ' '));
        form[0].reset();
        field('modem').typeahead('hide').val(row?.modem || '');
        suggestions = [];
        field('description').val(row?.wan || '').prop('readonly', edit);
        const inner = row?.inner || settings.defaultInner;
        field('tunnelLocal').val(inner['tunnel-local-addr']);
        field('tunnelPeer').val(inner['tunnel-remote-addr']);
        const builtIn = Object.keys(settings.defaultInner).every(key => inner[key] === settings.defaultInner[key]);
        field('tunnelMode').empty().append(
            new Option(page.data('unifi-default'), 'default'),
            new Option(page.data('manual-override'), 'manual')
        ).val(builtIn ? 'default' : 'manual').selectpicker('refresh');
        ['ipv6', 'nat'].forEach(name => field(name).prop('checked', edit ? row[name] : true));
        [4, 6].forEach(family => loadMonitor(family, row?.gateways[family]));
        $('#u5g-locked').toggleClass('hidden', !edit);
        const problem = row?.statusDetail || '';
        misconfigured.find('.u5g-problem').text(problem);
        misconfigured.find('.u5g-save-repair-help').toggleClass('hidden', !row?.repairOnSave);
        misconfigured.find('.u5g-apply-help').toggleClass('hidden', Boolean(row?.repairOnSave));
        misconfigured.toggleClass('hidden', !problem);
        notify(modalError, '');
        clearFormValidation(form.attr('id'));
        dialog.find('.modal-title').text(page.data(edit ? 'edit-title' : 'add-title'));
        dialog.find('.model-header-icon').toggleClass('fa-plus', !edit).toggleClass('fa-pencil', edit);
        if (advanced.hasClass('fa-toggle-on')) {
            advanced.trigger('click');
        }
        dialogState();
        dialog.modal('show');
        loadSuggestions();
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
        const data = {modem: field('modem').val().trim(), tunnelMode: field('tunnelMode').val()};
        if (data.tunnelMode === 'manual') {
            data.tunnelLocal = field('tunnelLocal').val().trim();
            data.tunnelPeer = field('tunnelPeer').val().trim();
        }
        ['ipv6', 'nat'].forEach(name => data[name] = field(name).is(':checked') ? '1' : '0');
        for (const family of [4, 6]) {
            if (family === 6 && data.ipv6 === '0') {
                continue;
            }
            const name = 'monitor' + family;
            const mode = field(name + '-mode').val();
            const input = field(name);
            if (mode === 'single' && !input.val().trim()) {
                showMonitorError(name, page.data('monitor-required'));
                return;
            }
            data[name] = mode === 'single' ? input.val().trim() : mode === 'auto' ? '' : mode;
        }
        if (editing) {
            data.id = editing.id;
        } else {
            data.description = field('description').val().trim();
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
                    if (['monitor4', 'monitor6'].includes(response.field)) {
                        showMonitorError(response.field, response.message);
                        return;
                    }
                    const useTunnelMode = ['tunnelLocal', 'tunnelPeer'].includes(response.field) &&
                        field('tunnelMode').val() === 'default';
                    const input = field(useTunnelMode ? 'tunnelMode' : response.field);
                    if (input.closest('[data-advanced="true"]').length && !advanced.hasClass('fa-toggle-on')) {
                        advanced.trigger('click');
                    }
                    handleFormValidation(form.attr('id'), {[input.attr('id')]: response.message});
                    if (useTunnelMode) {
                        input.closest('.bootstrap-select').find('button.dropdown-toggle').focus();
                    } else {
                        input.focus();
                    }
                } else {
                    notify(modalError, response.message || page.data('failed'));
                }
            }
        });
    }

    function showMonitorError(name, message) {
        if (!advanced.hasClass('fa-toggle-on')) {
            advanced.trigger('click');
        }
        dialogState();
        const mode = field(name + '-mode');
        const input = mode.val() === 'single' ? field(name) : mode;
        handleFormValidation(form.attr('id'), {[input.attr('id')]: message});
        if (input === mode) {
            mode.closest('.bootstrap-select').find('button.dropdown-toggle').focus();
        } else {
            input.focus();
        }
    }

    field('service').on('change', function () { run('setService', {enabled: this.checked ? '1' : '0'}); });
    field('multiple').on('change', function () { run('setMultiple', {enabled: this.checked ? '1' : '0'}); });
    generalAdvanced.on('click', function (event) {
        event.preventDefault();
        const expand = generalAdvanced.attr('aria-expanded') !== 'true';
        generalAdvanced.attr('aria-expanded', String(expand)).find('i')
            .toggleClass('fa-toggle-off', !expand).toggleClass('fa-toggle-on', expand);
        field('multiple-row').toggleClass('hidden', !expand);
    });
    deviceRows.on('click', '.u5g-enabled, .u5g-edit', function () {
        const id = $(this).closest('tr').attr('data-id');
        const row = settings.rows.find(device => device.id === id);
        if ($(this).hasClass('u5g-edit')) {
            openDevice(row);
        } else {
            run('setEnabled', {id, enabled: row.enabled ? '0' : '1'});
        }
    });
    deviceRows.on('click', '.u5g-repair', function () {
        const id = $(this).closest('tr').attr('data-id');
        const row = settings.rows.find(device => device.id === id);
        if (!row.modem) {
            openDevice(row);
            return;
        }
        run('repair', {id});
    });
    deviceRows.on('change', '.u5g-select', function () {
        deviceRows.find('.u5g-select').not(this).prop('checked', false);
        controls();
    });
    deviceRows.on('click', '.u5g-delete', function () {
        confirmDelete($(this).closest('tr').attr('data-id'));
    });
    field('add').on('click', function () { openDevice(null); });
    field('apply').on('click', function () { run('apply', {}); });
    field('delete').on('click', function () {
        const id = deviceRows.find('.u5g-select:checked').closest('tr').attr('data-id');
        confirmDelete(id);
    });
    field('ipv6').add(field('nat')).on('change', dialogState);
    field('tunnelMode').on('change', function () {
        clearFormValidation(form.attr('id'));
        dialogState();
    });
    field('tunnelPeer').after($('#u5g-tunnel-warning'));
    [4, 6].forEach(function (family) {
        const name = 'monitor' + family;
        field(name + '-mode').on('change', function () {
            const mode = $(this).val();
            const address = mode === 'auto' ? $(this).data('automatic-address') : mode;
            if (mode !== 'single' && address) {
                field(name).val(address);
            }
            clearFormValidation(form.attr('id'));
            dialogState();
        });
    });
    advanced.on('click', () => setTimeout(dialogState, 0));
    save.on('click', saveDevice);
    form.on('submit', function (event) {
        event.preventDefault();
        saveDevice();
    });
    dialog.on('shown.bs.modal', function () { field('modem').focus(); });
    dialog.on('hide.bs.modal', function () { field('modem').typeahead('hide'); });
    dialog.find('.modal-body').prepend(modalError, misconfigured, $('#u5g-nat-error'), $('#u5g-locked'));
    load();
});
</script>

<div id="u5g-settings"
     data-unifi-default="{{ lang._('UniFi Default') }}"
     data-manual-override="{{ lang._('Manual Override') }}"
     data-automatic="{{ lang._('Automatic') }}"
     data-single-host="{{ lang._('Single host') }}"
     data-public-dns="{{ lang._('Public DNS servers') }}"
     data-monitor-required="{{ lang._('Enter an IP address for this address family.') }}"
     data-enabled="{{ lang._('Enabled') }}"
     data-disabled="{{ lang._('Disabled') }}"
     data-failed="{{ lang._('Could not apply the 5G WAN settings.') }}"
     data-add-title="{{ lang._('Add device') }}"
     data-edit-title="{{ lang._('Edit device') }}"
     data-save="{{ lang._('Save') }}"
     data-save-repair="{{ lang._('Save and Repair') }}"
     data-delete-title="{{ lang._('Delete device') }}"
     data-delete-message="{{ lang._('Delete this device and its managed interface, gateways, and NAT rules?') }}"
     data-cancel="{{ lang._('Cancel') }}"
     data-confirm="{{ lang._('Delete') }}">
    <div class="content-box">
        <table class="table table-striped table-condensed">
            <thead><tr><th colspan="2">{{ lang._('General configuration') }}</th></tr>
                <tr><td colspan="2">
                    <a href="#" id="u5g-general-advanced" aria-expanded="false" aria-controls="u5g-multiple-row">
                        <i class="fa fa-toggle-off text-danger" aria-hidden="true"></i> {{ lang._('advanced mode') }}
                    </a>
                </td></tr></thead>
            <tbody>
                <tr>
                    <td class="col-sm-4">
                        <a id="help_for_u5g-service" class="showhelp" href="#"><i class="fa fa-info-circle"></i></a>
                        <label for="u5g-service">{{ lang._('Enable UniFi 5G WAN') }}</label>
                    </td>
                    <td>
                        <input type="checkbox" id="u5g-service" disabled>
                        <div class="hidden" data-for="help_for_u5g-service">
                            {{ lang._('Clear and apply to pause the 5G WAN and keep its settings.') }}
                        </div>
                    </td>
                </tr>
                <tr id="u5g-multiple-row" class="hidden">
                    <td>
                        <a id="help_for_u5g-multiple" class="showhelp" href="#"><i class="fa fa-info-circle"></i></a>
                        <label for="u5g-multiple">{{ lang._('Allow multiple UniFi 5G devices') }}</label>
                    </td>
                    <td>
                        <input type="checkbox" id="u5g-multiple" disabled>
                        <div class="hidden" data-for="help_for_u5g-multiple">
                            {{ lang._('Experimental. Tested with two simulated modems. Use gateway groups in firewall rules for client failover. Traffic from the firewall itself may need a separate outbound rule.') }}
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
    <div id="u5g-devices" class="content-box __mt hidden">
        <div class="table-responsive">
            <table class="table table-condensed table-hover table-striped">
                <thead>
                    <tr><th colspan="6">{{ lang._('Devices') }}</th></tr>
                    <tr>
                        <th></th>
                        <th>{{ lang._('Enabled') }}</th>
                        <th>{{ lang._('WAN') }}</th>
                        <th>{{ lang._('Modem IPv4') }}</th>
                        <th>{{ lang._('Status') }}</th>
                        <th>{{ lang._('Commands') }}</th>
                    </tr>
                </thead>
                <tbody id="u5g-device-rows">
                    <tr id="u5g-empty"><td colspan="6" class="text-center text-muted">{{ lang._('No devices') }}</td></tr>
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
    <div id="u5g-result" class="alert alert-danger __mt hidden" role="alert"></div>
    <section class="grid-bottom-reserve __mt">
        <div class="alert content-box" style="display: flex; align-items: center; margin-bottom: 0;">
            <button type="button" id="u5g-apply" class="btn btn-primary __mr" disabled>{{ lang._('Apply') }}</button>
            <div id="u5g-apply-message" class="hidden" role="status">
                {{ lang._('After changing settings, please remember to apply them.') }}
            </div>
        </div>
    </section>
</div>

<template id="u5g-device-template">
    <tr class="u5g-device-row">
        <td><input type="checkbox" class="u5g-select" aria-label="{{ lang._('Select device') }}"></td>
        <td>
            <button type="button" class="btn btn-link command-toggle u5g-enabled"
                    style="color: inherit; font-size: inherit; padding: 0;"
                    role="checkbox" aria-checked="false" aria-label="{{ lang._('Enable device') }}">
                <i class="fa fa-fw fa-square-o text-muted" aria-hidden="true"></i>
            </button>
        </td>
        <td class="u5g-wan"></td>
        <td class="u5g-address"></td>
        <td class="u5g-status"></td>
        <td>
            <button type="button" class="btn btn-xs btn-default bootgrid-tooltip command-edit u5g-edit"
                    title="{{ lang._('Edit device') }}" aria-label="{{ lang._('Edit device') }}">
                <span class="fa fa-fw fa-pencil" aria-hidden="true"></span>
            </button>
            <button type="button" class="btn btn-xs btn-default bootgrid-tooltip u5g-repair hidden"
                    title="{{ lang._('Repair misconfiguration') }}" aria-label="{{ lang._('Repair misconfiguration') }}">
                <span class="fa fa-fw fa-wrench" aria-hidden="true"></span>
            </button>
            <button type="button" class="btn btn-xs btn-default bootgrid-tooltip command-delete u5g-delete"
                    title="{{ lang._('Delete device') }}" aria-label="{{ lang._('Delete device') }}">
                <span class="fa fa-fw fa-trash-o" aria-hidden="true"></span>
            </button>
        </td>
    </tr>
</template>

<style>
.u5g-device-row.row-disabled { opacity: 0.4; }
</style>
<div id="u5g-locked" class="text-muted __mb hidden">
    {{ lang._('The interface name is fixed after creation.') }}
</div>
<div id="u5g-dialog-error" class="alert alert-danger hidden" role="alert"></div>
<div id="u5g-dialog-misconfigured" class="alert alert-danger hidden" role="alert">
    <strong>{{ lang._('Misconfigured') }}</strong>
    <p>
        <span class="u5g-problem"></span>
        <span class="u5g-save-repair-help">{{ lang._('Click Save and Repair, then Apply.') }}</span>
        <span class="u5g-apply-help">{{ lang._('Close this dialog, then click Apply.') }}</span>
    </p>
</div>
<div id="u5g-nat-error" class="alert alert-warning hidden" role="status"></div>
<div id="u5g-tunnel-warning" class="text-warning">
    <small>{{ lang._('The modem defines the addresses needed, using incorrect ones will result in no connection.') }}</small>
</div>
{{ partial('layout_partials/base_dialog', ['fields':setupForm, 'id':'u5g-device-dialog', 'label':lang._('Add device')]) }}
