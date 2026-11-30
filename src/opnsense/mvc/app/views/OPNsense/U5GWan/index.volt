<script>
$(function () {
    var confirmedSetup = null;
    var modem = $('#u5g-modem');
    var leases = new Map();

    // The widget otherwise handles Tab as a selection key.
    modem.on('keydown', function (event) {
        if (event.key === 'Tab' || event.keyCode === 9) {
            modem.typeahead('hide');
        }
    }).typeahead({
        autoSelect: false,
        minLength: 0,
        showHintOnFocus: true,
        source: function () {
            var now = Date.now() / 1000;
            return Array.from(leases.values()).filter(function (lease) {
                return !lease.expire || lease.expire > now;
            });
        },
        displayText: function (lease) {
            return typeof lease === 'string' ? lease : [lease.address, lease.hostname, lease.hwaddr]
                .filter(Boolean).join(' · ');
        },
        updater: function (lease) {
            return lease.address;
        }
    }).on('input', function () {
        modem.typeahead('lookup');
    });

    $('#u5g-parent').on('change', function () {
        var parent = $(this).val();
        var scopedLeases = new Map();
        leases = scopedLeases;
        modem.typeahead('hide');
        if (!parent || parent === 'auto') {
            return;
        }

        [
            '/api/dnsmasq/leases/search/',
            '/api/kea/leases4/search/'
        ].forEach(function (endpoint) {
            ajaxCall(endpoint, {selected_interfaces: [parent], selected_protocol: 'ipv4'}, function (data) {
                if (leases !== scopedLeases) {
                    return;
                }
                (data?.rows || []).forEach(function (lease) {
                    if (lease.if_name === parent && (lease.state === undefined || lease.state === 0)) {
                        scopedLeases.set(lease.address, lease);
                    }
                });
                if (modem.is(':focus')) {
                    modem.typeahead('lookup');
                }
            });
        });
    });

    function load() {
        $.getJSON('/api/u5gwan/service/get', function(data) {
            var parents = $('#u5g-parent');
            var selection = parents.val();
            parents.empty().append($('<option>').val('auto').text(parents.data('automatic')));
            Object.entries(data.parents).forEach(function(entry) {
                $('<option>').val(entry[0]).text(entry[1] + ' (' + entry[0] + ')').appendTo(parents);
            });
            parents.val(Object.hasOwn(data.parents, selection) ? selection : 'auto');
            if (parents.val() !== selection) {
                parents.trigger('change');
            }
            $('#u5g-create-panel').toggle(!data.managed);
            $('#u5g-managed-panel').toggle(data.managed);
            $('#u5g-device').text(data.device || '—');
            $('#u5g-repair').toggle(data.enabled);
            $('#u5g-enabled').prop('checked', data.enabled).prop('disabled', !data.device);
            $('#u5g-diagnostics').toggle(Boolean(data.device));
            if (data.device) {
                diagnostics();
            }
        });
    }

    function diagnostics() {
        var panel = $('#u5g-diagnostics');
        var button = $('#u5g-refresh').prop('disabled', true);
        var summary = $('#u5g-diagnostic-summary').text('');
        var rows = $('#u5g-diagnostic-gateways').empty();
        $.getJSON('/api/u5gwan/service/diagnostics', function(data) {
            if (!data.available) {
                summary.text(panel.data('unavailable'));
                return;
            }
            var lease = panel.data(data.enabled ? (data.observer ? 'waiting' : 'stopped') : 'disabled');
            if (data.address) {
                lease = data.address + '/128';
                if (data.lifetime !== null) {
                    lease += ' · ' + data.lifetime + ' s';
                }
                lease += ' · ' + panel.data(data.aliasReady ? 'matched' : 'unmatched');
            }
            summary.text(data.device + ' · ' + panel.data(data.configured ? 'configured' : 'missing') + ' · ' + lease);
            data.gateways.forEach(function(gateway) {
                var loss = gateway.loss && gateway.loss !== '~' ? ' · ' + gateway.loss + ' ' + panel.data('loss') : '';
                $('<li>').text(gateway.name + ' · ' + gateway.status + loss).appendTo(rows);
            });
        }).fail(function() {
            summary.text(panel.data('unavailable'));
        }).always(function() {
            button.prop('disabled', false);
        });
    }

    $('#u5g-refresh').on('click', diagnostics);

    function provision(button, endpoint, data) {
        button.prop('disabled', true);
        var result = $('#u5g-provision-result');
        ajaxCall('/api/u5gwan/service/' + endpoint, data, function (resp) {
            button.prop('disabled', false);
            result.text(resp.status === 'ok' ? result.data('saved') : (resp.message || result.data('failed')));
            load();
        }, function () {
            button.prop('disabled', false);
            result.text(result.data('failed'));
            load();
        });
    }

    function setupInput() {
        return {
            modem: $('#u5g-modem').val().trim(),
            parent: $('#u5g-parent').val(),
            description: $('#u5g-description').val(),
            ipv6: $('#u5g-ipv6').is(':checked') ? '1' : '0',
            nat: $('#u5g-nat').is(':checked') ? '1' : '0',
            activate: $('#u5g-activate').is(':checked') ? '1' : '0',
            monitor4: $('#u5g-monitor4').val(),
            monitor6: $('#u5g-monitor6').val(),
            name4: $('#u5g-name4').val(),
            name6: $('#u5g-name6').val()
        };
    }

    function clearPreview() {
        confirmedSetup = null;
        $('#u5g-plan').hide();
    }

    $('#u5g-create-panel').on('input change', 'input, select', function () {
        clearPreview();
        $('#u5g-advanced-ipv6').toggle($('#u5g-ipv6').is(':checked'));
    });

    $('#u5g-preview').on('click', function () {
        var button = $(this).prop('disabled', true);
        var input = setupInput();
        var result = $('#u5g-provision-result').empty();
        clearPreview();
        ajaxCall('/api/u5gwan/service/preview', input, function (resp) {
            button.prop('disabled', false);
            if (JSON.stringify(input) !== JSON.stringify(setupInput())) {
                return;
            }
            if (resp.status !== 'ok') {
                result.text(resp.message || result.data('failed'));
                return;
            }
            var plan = resp.plan;
            var summary = $('#u5g-plan');
            $('#u5g-plan-parent').text(plan.parent + ' (' + plan.parentAddress + ')');
            $('#u5g-plan-interface').text(
                plan.description + ' (' + plan.interface + ', ' + plan.device + ', ' + plan.local4 + ')'
            );
            var gatewayRows = $('#u5g-plan-gateways').empty();
            Object.entries(plan.gateways).forEach(function (entry) {
                var gateway = entry[1];
                var row = $('<li>').text(entry[0] + ' · ' + gateway.peer + ' · ' + gateway.monitor);
                row.appendTo(gatewayRows);
            });
            $('#u5g-plan-gateway-state').text(summary.data(plan.activate ? 'active' : 'inactive'));
            $('#u5g-plan-mode').text(summary.data(plan.natMode) || plan.natMode);
            $('#u5g-plan-nat4').text(summary.data(plan.nat4 ? 'plugin' :
                (['automatic', 'hybrid'].includes(plan.natMode) ? 'native' : 'unchanged')));
            $('#u5g-plan-nat6').text(summary.data(plan.nat6 ? 'plugin' : 'unchanged'));
            $('.u5g-plan-ipv6').toggle(plan.ipv6);
            $('#u5g-plan-alias').text(plan.alias);
            confirmedSetup = Object.assign({}, input, {fingerprint: resp.fingerprint});
            summary.show();
        }, function () {
            button.prop('disabled', false);
            result.text(result.data('failed'));
        });
    });

    $('#u5g-create').on('click', function () {
        if (confirmedSetup) {
            provision($(this), 'create', confirmedSetup);
            clearPreview();
        }
    });

    $('#u5g-repair').on('click', function () {
        provision($(this), 'repair', {});
    });

    $('#u5g-enabled').on('change', function () {
        provision($(this), 'set_enabled', {enabled: this.checked ? '1' : '0'});
    });

    $('#u5g-delete').on('click', function () {
        if (window.confirm($(this).data('confirmation'))) {
            provision($(this), 'delete', {});
        }
    });

    load();
});
</script>

<div class="content-box">
    <div id="u5g-create-panel" style="display: none;">
        <table class="table table-striped">
            <tr>
                <th><label for="u5g-parent">{{ lang._('Modem-facing interface') }}</label></th>
                <td><select id="u5g-parent" class="form-control" data-automatic="{{ lang._('Automatic') }}">
                    <option value="auto">{{ lang._('Automatic') }}</option>
                </select></td>
            </tr>
            <tr>
                <th><label for="u5g-modem">{{ lang._('Modem LAN IPv4 address') }}</label></th>
                <td style="position: relative;">
                    <input id="u5g-modem" class="form-control" type="text" autocomplete="off"
                        spellcheck="false" aria-describedby="u5g-modem-help">
                    <span id="u5g-modem-help" class="help-block">
                        {{ lang._('Enter an IPv4 address or select an interface to search its DHCP leases by hostname, IP, or MAC.') }}
                    </span>
                </td>
            </tr>
            <tr>
                <th><label for="u5g-description">{{ lang._('Interface description') }}</label></th>
                <td><input id="u5g-description" class="form-control" type="text" maxlength="29" placeholder="WAN_U5G"
                           pattern="[A-Za-z][A-Za-z0-9_]{0,28}" spellcheck="false"></td>
            </tr>
            <tr>
                <th><label for="u5g-ipv6">{{ lang._('Provision IPv6') }}</label></th>
                <td><input id="u5g-ipv6" type="checkbox" checked></td>
            </tr>
            <tr>
                <th><label for="u5g-nat">{{ lang._('Outbound NAT for forwarded traffic') }}</label></th>
                <td><input id="u5g-nat" type="checkbox">
                    {{ lang._('OPNsense can generate IPv4 NAT automatically. Plugin-managed IPv6 NAT requires Hybrid or Manual mode.') }}</td>
            </tr>
            <tr>
                <th><label for="u5g-activate">{{ lang._('Enable WAN during setup') }}</label></th>
                <td><input id="u5g-activate" type="checkbox">
                    {{ lang._('Enabled gateways can participate in OPNsense route selection.') }}</td>
            </tr>
        </table>
        <details>
            <summary>{{ lang._('Advanced gateway settings') }}</summary>
            <p>{{ lang._('Blank gateway names use the interface description. Use dedicated monitor targets for this WAN.') }}</p>
            <label for="u5g-monitor4">{{ lang._('IPv4 monitor address') }}</label>
            <input id="u5g-monitor4" class="form-control" placeholder="{{ lang._('Automatic') }}">
            <label for="u5g-name4">{{ lang._('IPv4 gateway name') }}</label>
            <input id="u5g-name4" class="form-control" maxlength="32" placeholder="{{ lang._('Automatic') }}">
            <div id="u5g-advanced-ipv6">
                <label for="u5g-monitor6">{{ lang._('IPv6 monitor address') }}</label>
                <input id="u5g-monitor6" class="form-control" placeholder="{{ lang._('Automatic') }}">
                <label for="u5g-name6">{{ lang._('IPv6 gateway name') }}</label>
                <input id="u5g-name6" class="form-control" maxlength="32" placeholder="{{ lang._('Automatic') }}">
            </div>
        </details>
        <button id="u5g-preview" type="button" class="btn btn-default">{{ lang._('Preview 5G WAN') }}</button>
        <div id="u5g-plan" style="display: none;"
             data-active="{{ lang._('Enabled') }}" data-inactive="{{ lang._('Disabled') }}"
             data-automatic="{{ lang._('Automatic') }}" data-hybrid="{{ lang._('Hybrid') }}"
             data-advanced="{{ lang._('Manual') }}" data-disabled="{{ lang._('Disabled') }}"
             data-plugin="{{ lang._('Add an outbound rule') }}"
             data-native="{{ lang._('Automatic when the gateway is enabled') }}"
             data-unchanged="{{ lang._('No rule added') }}">
            <dl>
                <dt>{{ lang._('Modem-facing interface') }}</dt>
                <dd id="u5g-plan-parent"></dd>
                <dt>{{ lang._('New GRE assignment') }}</dt>
                <dd id="u5g-plan-interface"></dd>
                <dt>{{ lang._('Gateways and monitor addresses') }}</dt>
                <dd><span id="u5g-plan-gateway-state"></span><ul id="u5g-plan-gateways"></ul></dd>
                <dt>{{ lang._('Outbound NAT mode') }}</dt>
                <dd id="u5g-plan-mode"></dd>
                <dt>{{ lang._('IPv4 outbound NAT') }}</dt>
                <dd id="u5g-plan-nat4"></dd>
                <dt class="u5g-plan-ipv6">{{ lang._('IPv6 outbound NAT') }}</dt>
                <dd class="u5g-plan-ipv6" id="u5g-plan-nat6"></dd>
                <dt class="u5g-plan-ipv6">{{ lang._('IPv6 lease alias') }}</dt>
                <dd class="u5g-plan-ipv6" id="u5g-plan-alias"></dd>
            </dl>
            <button id="u5g-create" type="button" class="btn btn-primary">{{ lang._('Apply 5G WAN') }}</button>
        </div>
    </div>
    <div id="u5g-managed-panel" style="display: none;">
        <p>{{ lang._('Managed GRE device') }} <strong id="u5g-device"></strong></p>
        <p>
            <label><input type="checkbox" id="u5g-enabled"> {{ lang._('Enable 5G WAN') }}</label>
        </p>
        <button id="u5g-repair" type="button" class="btn btn-default">{{ lang._('Reconcile WAN') }}</button>
        <button id="u5g-delete" type="button" class="btn btn-danger"
                data-confirmation="{{ lang._('Delete the managed GRE, interface, gateways, lease alias, and outbound NAT rules?') }}">
            {{ lang._('Delete WAN setup') }}
        </button>
    </div>
    <p id="u5g-provision-result" role="status" style="white-space: pre-line;" data-saved="{{ lang._('5G WAN configuration applied') }}"
       data-failed="{{ lang._('Unable to configure the 5G WAN. Check the system log.') }}"></p>
</div>
<div id="u5g-diagnostics" class="content-box" style="display: none;"
     data-configured="{{ lang._('GRE configured') }}" data-missing="{{ lang._('GRE unavailable') }}"
     data-disabled="{{ lang._('IPv6 lease disabled') }}" data-stopped="{{ lang._('IPv6 lease service is stopped') }}"
     data-waiting="{{ lang._('Waiting for a usable IPv6 lease') }}"
     data-matched="{{ lang._('NAT alias matches') }}" data-unmatched="{{ lang._('NAT alias is not synchronized') }}"
     data-unavailable="{{ lang._('Status unavailable. Check the system log.') }}"
     data-loss="{{ lang._('loss') }}">
    <p id="u5g-diagnostic-summary" role="status"></p>
    <ul id="u5g-diagnostic-gateways"></ul>
    <button id="u5g-refresh" class="btn btn-default" type="button">{{ lang._('Refresh status') }}</button>
</div>
