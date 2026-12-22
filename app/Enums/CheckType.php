<?php

namespace App\Enums;

enum CheckType: string
{
    case Http = 'http';
    case Ping = 'ping';
    case Tcp = 'tcp';
    case Dns = 'dns';
    case Heartbeat = 'heartbeat';
    case Agent = 'agent';
    case Container = 'container';

    public function label(): string
    {
        return match ($this) {
            self::Http => 'HTTP',
            self::Ping => 'Ping',
            self::Tcp => 'TCP port',
            self::Dns => 'DNS record',
            self::Heartbeat => 'Heartbeat',
            self::Agent => 'Server agent',
            self::Container => 'Docker container',
        };
    }

    /** Pharos contacts nothing for this kind: it judges what was sent in. */
    public function isPushed(): bool
    {
        return in_array($this, [self::Heartbeat, self::Agent, self::Container], true);
    }

    /** The values of the kinds a probe location may never be asked to run. @return list<string> */
    public static function pushedValues(): array
    {
        return array_values(array_map(fn (self $type) => $type->value, array_filter(self::cases(), fn (self $type) => $type->isPushed())));
    }
}
