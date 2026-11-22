<?php
// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Axitrace\OpenCart\Core\Purchase;

/** The buyer as the ad platforms match on it: e-mail, phone, name and the payment address. */
final class OrderCustomer
{
    private string $email;
    private string $phone;
    private string $firstName;
    private string $lastName;
    private string $city;
    private string $zip;
    private string $countryIso;
    private string $zoneCode;

    public function __construct(
        string $email = '',
        string $phone = '',
        string $firstName = '',
        string $lastName = '',
        string $city = '',
        string $zip = '',
        string $countryIso = '',
        string $zoneCode = ''
    ) {
        $this->email = trim($email);
        $this->phone = trim($phone);
        $this->firstName = trim($firstName);
        $this->lastName = trim($lastName);
        $this->city = trim($city);
        $this->zip = trim($zip);
        $this->countryIso = strtoupper(trim($countryIso));
        $this->zoneCode = strtoupper(trim($zoneCode));
    }

    public function email(): string { return $this->email; }
    public function phone(): string { return $this->phone; }
    public function firstName(): string { return $this->firstName; }
    public function lastName(): string { return $this->lastName; }
    public function city(): string { return $this->city; }
    public function zip(): string { return $this->zip; }
    /** ISO 3166-1 alpha-2 of the payment country, or ''. */
    public function countryIso(): string { return $this->countryIso; }
    /** The zone (state) code of the payment address, or ''. */
    public function zoneCode(): string { return $this->zoneCode; }
}
