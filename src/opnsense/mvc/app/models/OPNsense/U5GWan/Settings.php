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

    public function multiple(): bool
    {
        return (string) $this->allowMultiple === '1';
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
