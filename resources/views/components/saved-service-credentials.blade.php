@props(['credentials'])

        @if(empty($credentials))
            <p class="mt-4">{{ __('No VM credentials have been saved for this service.') }}</p>
        @elseif(isset($credentials['hosting_username']))
            <dl class="grid gap-4 mt-4">
                <div>
                    <dt class="font-semibold">{{ __('Hosting panel') }}</dt>
                    <dd><a href="{{ $credentials['hosting_panel_url'] }}" target="_blank" rel="noopener noreferrer"
                           class="text-primary underline">{{ __('Open ISPmanager') }}</a></dd>
                </div>
                <div>
                    <dt class="font-semibold">{{ __('Username') }}</dt>
                    <dd class="break-all font-mono">{{ $credentials['hosting_username'] }}</dd>
                </div>
            </dl>
            <details class="mt-4">
                <summary class="cursor-pointer text-primary">{{ __('Show saved password') }}</summary>
                <p class="font-mono break-all mt-2">{{ $credentials['hosting_password'] }}</p>
            </details>
        @else
            <dl class="grid gap-4 mt-4">
                @php($ipv6 = isset($credentials['assigned_ipv6_list']) ? ['assigned_ipv6_list' => 'IPv6 addresses'] : ['assigned_ipv6' => 'IPv6 address'])
                @foreach(['cloud_init_username' => 'SSH username', 'assigned_ipv4_list' => 'IPv4 addresses', 'assigned_ipv4' => 'Primary IPv4 address', 'assigned_ipv4_private' => 'Private IPv4 address', ...$ipv6, 'proxmox_vm_id' => 'VM ID', 'proxmox_node' => 'Proxmox node'] as $key => $label)
                    @if(isset($credentials[$key]))
                    <div>
                        <dt class="font-semibold">{{ __($label) }}</dt>
                        <dd class="break-all font-mono">{{ $credentials[$key] }}</dd>
                    </div>
                    @endif
                @endforeach
            </dl>
            @if(isset($credentials['cloud_init_password']))
            <details class="mt-4">
                <summary class="cursor-pointer text-primary">{{ __('Show saved password') }}</summary>
                <p class="font-mono break-all mt-2">{{ $credentials['cloud_init_password'] }}</p>
                <p>{{ __('A password changed inside the VM may differ from this saved password.') }}</p>
            </details>
            @endif
        @endif
