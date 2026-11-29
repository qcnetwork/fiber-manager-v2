<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreInstallRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'phone_wa' => ['required', 'string', 'regex:/^\+?[0-9\s\-]{8,20}$/', 'regex:/^(\D*\d){8}/'],
            'address' => ['required', 'string', 'max:500'],
            'package' => ['required', 'string'],
            'custom_mbps' => ['exclude_unless:package,custom', 'required', 'integer', 'min:1', 'max:10000'],
            'custom_price' => ['exclude_unless:package,custom', 'required', 'integer', 'min:1'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,heic,heif', 'max:10240'],
            'email' => ['nullable', 'email'],
            'province' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'village' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nama', 'phone_wa' => 'nomor WA', 'address' => 'alamat', 'package' => 'paket',
            'custom_mbps' => 'kecepatan', 'custom_price' => 'harga', 'photo' => 'foto', 'note' => 'catatan',
        ];
    }
}
