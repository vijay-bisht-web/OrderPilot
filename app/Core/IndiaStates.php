<?php

/** Turns state codes (WooCommerce sends "PB") into names ("Punjab"). */
class IndiaStates
{
    public const NAMES = [
        'AN' => 'Andaman and Nicobar Islands', 'AP' => 'Andhra Pradesh', 'AR' => 'Arunachal Pradesh', 'AS' => 'Assam',
        'BR' => 'Bihar', 'CH' => 'Chandigarh', 'CT' => 'Chhattisgarh', 'DD' => 'Daman and Diu', 'DL' => 'Delhi',
        'DN' => 'Dadra and Nagar Haveli', 'GA' => 'Goa', 'GJ' => 'Gujarat', 'HP' => 'Himachal Pradesh', 'HR' => 'Haryana',
        'JH' => 'Jharkhand', 'JK' => 'Jammu and Kashmir', 'KA' => 'Karnataka', 'KL' => 'Kerala', 'LA' => 'Ladakh',
        'LD' => 'Lakshadweep', 'MH' => 'Maharashtra', 'ML' => 'Meghalaya', 'MN' => 'Manipur', 'MP' => 'Madhya Pradesh',
        'MZ' => 'Mizoram', 'NL' => 'Nagaland', 'OR' => 'Odisha', 'PB' => 'Punjab', 'PY' => 'Puducherry', 'RJ' => 'Rajasthan',
        'SK' => 'Sikkim', 'TN' => 'Tamil Nadu', 'TR' => 'Tripura', 'TS' => 'Telangana', 'UK' => 'Uttarakhand',
        'UP' => 'Uttar Pradesh', 'WB' => 'West Bengal',
    ];

    public static function name(?string $codeOrName): string
    {
        $value = trim((string) $codeOrName);

        return self::NAMES[strtoupper($value)] ?? $value;
    }
}
