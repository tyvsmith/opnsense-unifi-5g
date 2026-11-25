<script>
$(function () {
    function options(element, values, selection) {
        var placeholder = element.data('placeholder');
        element.empty().append($('<option>').val('').text(placeholder));
        values.forEach(function(value) {
            $('<option>').val(value).text(value).appendTo(element);
        });
        if (selection) {
            element.val(selection);
        }
    }

    function load() {
        $.getJSON('/api/u5gwan/service/get', function(data) {
            options($('#u5g-gateway'), data.gateways, data.settings.gateway);
            options($('#u5g-alias'), data.aliases, data.settings.alias);
            $('#u5g-create-panel').toggle(!data.managed && !data.enabled);
            $('#u5g-managed-panel').toggle(data.managed);
            $('#u5g-device').text(data.device);
            $('#u5g-repair').toggle(Boolean(data.device));
            $('#u5g-forget').toggle(data.managed && !data.device && !data.enabled);
            $('#u5g-retired').toggle(data.managed && !data.device);
            $('#u5g-attachment-panel').toggle(data.enabled || Boolean(data.settings.gateway));
            $('#u5g-enable-help').toggle(data.managed && Boolean(data.settings.gateway) && !data.gateways.length);
            $('#u5g-enabled').prop('checked', data.enabled);
            $('#u5g-save').prop('disabled', data.managed && !data.gateways.length && !data.enabled);
        });
    }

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

    $('#u5g-create').on('click', function () {
        provision($(this), 'create', {
            modem: $('#u5g-modem').val().trim(),
            ipv6: $('#u5g-ipv6').is(':checked') ? '1' : '0',
            nat: $('#u5g-nat').is(':checked') ? '1' : '0',
            monitor4: $('#u5g-monitor4').val(),
            monitor6: $('#u5g-monitor6').val(),
            name4: $('#u5g-name4').val(),
            name6: $('#u5g-name6').val()
        });
    });

    $('#u5g-repair').on('click', function () {
        provision($(this), 'repair', {});
    });

    $('#u5g-forget').on('click', function () {
        provision($(this), 'forget', {});
    });

    $('#u5g-save').on('click', function () {
        var button = $(this).prop('disabled', true);
        ajaxCall('/api/u5gwan/service/apply', {
            enabled: $('#u5g-enabled').is(':checked') ? '1' : '0',
            gateway: $('#u5g-gateway').val(),
            alias: $('#u5g-alias').val()
        }, function(data) {
            button.prop('disabled', false);
            $('#u5g-result').text(data.status === 'ok' ? $('#u5g-result').data('saved') : $('#u5g-result').data('failed'));
            load();
        }, function() {
            button.prop('disabled', false);
            $('#u5g-result').text($('#u5g-result').data('failed'));
        });
    });

    load();
});
</script>

<div class="content-box">
    <div id="u5g-create-panel" style="display: none;">
        <table class="table table-striped">
            <tr>
                <th><label for="u5g-modem">{{ lang._('Modem LAN IPv4 address') }}</label></th>
                <td><input id="u5g-modem" class="form-control" type="text" inputmode="decimal"></td>
            </tr>
            <tr>
                <th><label for="u5g-ipv6">{{ lang._('Provision IPv6') }}</label></th>
                <td><input id="u5g-ipv6" type="checkbox" checked></td>
            </tr>
            <tr>
                <th><label for="u5g-nat">{{ lang._('Outbound NAT for forwarded traffic') }}</label></th>
                <td><input id="u5g-nat" type="checkbox">
                    {{ lang._('Creating extra rules requires Hybrid or Manual outbound NAT.') }}</td>
            </tr>
        </table>
        <details>
            <summary>{{ lang._('Advanced gateway settings') }}</summary>
            <p>{{ lang._('Use dedicated targets. OPNsense routes each target through this WAN.') }}</p>
            <label for="u5g-monitor4">{{ lang._('IPv4 monitor address') }}</label>
            <input id="u5g-monitor4" class="form-control" placeholder="{{ lang._('Automatic') }}">
            <label for="u5g-monitor6">{{ lang._('IPv6 monitor address') }}</label>
            <input id="u5g-monitor6" class="form-control" placeholder="{{ lang._('Automatic') }}">
            <label for="u5g-name4">{{ lang._('IPv4 gateway name') }}</label>
            <input id="u5g-name4" class="form-control" maxlength="32" placeholder="{{ lang._('Automatic') }}">
            <label for="u5g-name6">{{ lang._('IPv6 gateway name') }}</label>
            <input id="u5g-name6" class="form-control" maxlength="32" placeholder="{{ lang._('Automatic') }}">
        </details>
        <button id="u5g-create" type="button" class="btn btn-primary">{{ lang._('Add 5G WAN') }}</button>
    </div>
    <div id="u5g-managed-panel" style="display: none;">
        <p>{{ lang._('Managed GRE device') }} <strong id="u5g-device"></strong></p>
        <p>{{ lang._('Enable the 5G gateways and select how traffic uses them under System → Gateways.') }}</p>
        <button id="u5g-repair" type="button" class="btn btn-default">{{ lang._('Reconcile WAN') }}</button>
        <p id="u5g-retired">{{ lang._('The native GRE was deleted. Disable the lease service before clearing the saved setup.') }}</p>
        <button id="u5g-forget" type="button" class="btn btn-default">{{ lang._('Clear retired setup') }}</button>
    </div>
    <p id="u5g-provision-result" role="status" data-saved="{{ lang._('5G WAN configuration applied') }}"
       data-failed="{{ lang._('Unable to configure the 5G WAN. Check the system log.') }}"></p>
</div>
<div id="u5g-attachment-panel" class="content-box" style="display: none;">
    <p id="u5g-enable-help" style="display: none;">{{ lang._('Enable the monitored IPv6 gateway in System → Gateways before starting the lease service.') }}</p>
    <table class="table table-striped">
        <tr>
            <th><label for="u5g-enabled">{{ lang._('Enable IPv6 lease service') }}</label></th>
            <td><input type="checkbox" id="u5g-enabled"></td>
        </tr>
        <tr>
            <th><label for="u5g-gateway">{{ lang._('GRE IPv6 gateway') }}</label></th>
            <td><select id="u5g-gateway" class="form-control" data-placeholder="{{ lang._('Select a GRE gateway') }}"></select></td>
        </tr>
        <tr>
            <th><label for="u5g-alias">{{ lang._('External NAT alias') }}</label></th>
            <td><select id="u5g-alias" class="form-control" data-placeholder="{{ lang._('Select an External alias') }}"></select></td>
        </tr>
    </table>
    <div class="col-md-12">
        <button type="button" id="u5g-save" class="btn btn-primary">{{ lang._('Apply') }}</button>
        <span id="u5g-result" role="status" data-saved="{{ lang._('Settings applied') }}"
              data-failed="{{ lang._('Unable to apply settings. Check the GRE gateway and system log.') }}"></span>
    </div>
</div>
