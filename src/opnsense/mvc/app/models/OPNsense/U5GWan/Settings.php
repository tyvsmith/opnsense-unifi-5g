<?php

namespace OPNsense\U5GWan;

use InvalidArgumentException;
use OPNsense\Base\BaseModel;

class Settings extends BaseModel
{
    public function devices(): array
    {
        $devices = [];
        foreach ($this->devices->device->iterateItems() as $id => $node) {
            $devices[$id] = new Device($id, $node);
        }
        return $devices;
    }

    public function device(string $id): Device
    {
        return $this->devices()[$id] ?? throw new InvalidArgumentException('The saved device no longer exists.');
    }

    public function addDevice(): Device
    {
        $node = $this->devices->device->Add();
        return new Device((string) $node->getAttribute('uuid'), $node);
    }

    public function serviceEnabled(bool $includePending = true): bool
    {
        $enabled = $includePending && (string) $this->pendingServiceEnabled !== '' ?
            (string) $this->pendingServiceEnabled : (string) $this->serviceEnabled;
        return $enabled !== '' ? $enabled === '1' :
            array_filter($this->devices(), static fn (Device $device) => $device->managedGre !== '') !== [];
    }

    public function multiple(bool $includePending = true): bool
    {
        return ($includePending && (string) $this->pendingAllowMultiple !== '' ?
            (string) $this->pendingAllowMultiple : (string) $this->allowMultiple) === '1';
    }

    public function shouldEnable(Device $device): bool
    {
        return $this->serviceEnabled() && $device->configuredEnabled();
    }

    public function hasPendingChanges(): bool
    {
        return (string) $this->pendingApply === '1' ||
            (string) $this->pendingServiceEnabled !== '' || (string) $this->pendingAllowMultiple !== '' ||
            $this->pendingMonitorRoutes() !== [] ||
            array_filter($this->devices(), $this->hasPendingDeviceChanges(...)) !== [];
    }

    public function hasPendingDeviceChanges(Device $device): bool
    {
        $options = $device->pendingOptions();
        return $device->pendingEnabled !== '' ||
            ($device->pendingCreate() && $this->shouldEnable($device)) ||
            ($options && (!empty($options['repair']) || $this->shouldEnable($device) ||
                ManagedWan::configurationProblem($device, $options['ipv6'] ?? null) === null));
    }

    public function overlappingGre(): bool
    {
        return (string) $this->overlappingGre === '1';
    }

    public function pendingMonitorRoutes(): array
    {
        return json_decode((string) $this->pendingMonitorRoutes, true) ?: [];
    }
}
