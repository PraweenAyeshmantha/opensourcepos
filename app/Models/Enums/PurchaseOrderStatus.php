<?php

namespace App\Models\Enums;

enum PurchaseOrderStatus: string
{
    case Draft             = 'draft';
    case Sent              = 'sent';
    case PartiallyReceived = 'partially_received';
    case Received          = 'received';
    case Cancelled         = 'cancelled';

    /**
     * Statuses whose goods are still expected, so a receiving can be booked against them.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Sent, self::PartiallyReceived];
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /**
     * The steps back out of Received and PartiallyReceived happen when a linked receiving is deleted.
     */
    public function canBecome(self $next): bool
    {
        return match ($this) {
            self::Draft             => in_array($next, [self::Sent, self::Cancelled], true),
            self::Sent              => in_array($next, [self::PartiallyReceived, self::Received, self::Cancelled], true),
            self::PartiallyReceived => in_array($next, [self::Sent, self::Received, self::Cancelled], true),
            self::Received          => in_array($next, [self::Sent, self::PartiallyReceived], true),
            self::Cancelled         => false,
        };
    }

    public function label(): string
    {
        return lang('Purchase_orders.status_' . $this->value);
    }

    /**
     * Colour of the status tag, from public/css/people_lists.css.
     */
    public function tagClass(): string
    {
        return match ($this) {
            self::Draft             => 'pl-tag-outline',
            self::Sent              => 'pl-tag-group',
            self::PartiallyReceived => 'pl-tint-4',
            self::Received          => 'pl-tint-2',
            self::Cancelled         => 'pl-tag-off',
        };
    }
}
