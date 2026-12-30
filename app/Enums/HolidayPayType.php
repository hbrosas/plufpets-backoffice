<?php

namespace App\Enums;

enum HolidayPayType: string
{
    case None = '0';
    case OneHundred = '100';
    case OneThirty = '130';
    case OneFifty = '150';
    case TwoHundred = '200';
    case TwoSixty = '260';
    case ThreeHundred = '300';
    case Custom = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::None => 'No pay',
            self::OneHundred => '100%',
            self::OneThirty => '130%',
            self::OneFifty => '150%',
            self::TwoHundred => '200%',
            self::TwoSixty => '260%',
            self::ThreeHundred => '300%',
            self::Custom => 'Custom',
        };
    }

    public function multiplier(?float $customPercent = null): float
    {
        if ($this === self::Custom) {
            return ((float) $customPercent) / 100;
        }

        return ((float) $this->value) / 100;
    }

    public function percent(?float $customPercent = null): string
    {
        $value = $this === self::Custom ? (float) $customPercent : (float) $this->value;

        return number_format($value, 2, '.', '');
    }

    public static function defaultFor(HolidayType $type, bool $worked): self
    {
        if ($worked) {
            return $type === HolidayType::Special ? self::OneThirty : self::OneHundred;
        }

        return $type === HolidayType::Regular ? self::OneHundred : self::None;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $type): array => [
            'value' => $type->value,
            'label' => $type->label(),
        ], self::cases());
    }
}
