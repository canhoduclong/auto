<?php

namespace App\Services;

use App\Models\TruckStation;
use Illuminate\Support\Str;

class TruckStationMatcher
{
    private function text(?string $value): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower(Str::ascii($value ?? '', 'vi')));
    }

    private function phone(?string $value): string
    {
        $digits = preg_replace('/\D/', '', $value ?? '');
        return preg_replace('/^(?:00)?84(?=\d{9}$)/', '0', $digits);
    }

    public function find(array $input, ?int $except = null): ?TruckStation
    {
        $name = $this->text($input['name']);
        $address = $this->text($input['address'] ?? null);
        $phone = $this->phone($input['phone'] ?? null);
        $brand = $input['brand_id'] ?? null;

        return TruckStation::query()->when($except, fn ($q) => $q->whereKeyNot($except))
            ->orderByDesc('is_active')->orderBy('id')
            ->cursor()->first(function (TruckStation $station) use ($name, $address, $phone, $brand) {
                $sameName = $name !== '' && $this->text($station->name) === $name;
                $sameAddress = $address !== '' && $this->text($station->address) === $address;
                $samePhone = $phone !== '' && $this->phone($station->phone) === $phone;
                $sameBrand = $brand && (int) $station->brand_id === (int) $brand;
                $nameOnly = !$brand && $address === '' && $phone === '';

                // Different branches often share a hotline.
                return ($sameName && ($sameBrand || $sameAddress || $samePhone || $nameOnly))
                    || ($sameAddress && $samePhone);
            });
    }
}
