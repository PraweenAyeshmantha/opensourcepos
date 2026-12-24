<?php

namespace Tests\Support;

use Config\Database;

trait RewardCustomerFixtureTrait
{
    /**
     * Leaves points out of the insert when none are given, as the customer form does.
     */
    protected function createRewardCustomer(?float $points = null, ?int $packageId = null): int
    {
        $db = Database::connect();

        $db->table('people')->insert([
            'first_name'   => 'Loyal',
            'last_name'    => 'Customer',
            'phone_number' => '0771234567',
            'email'        => 'loyal-' . uniqid() . '@test.com',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $personId = (int) $db->insertID();

        $customer = ['person_id' => $personId, 'employee_id' => 1, 'package_id' => $packageId];
        if ($points !== null) {
            $customer['points'] = $points;
        }
        $db->table('customers')->insert($customer);

        return $personId;
    }

    protected function rewardBalance(int $personId): float
    {
        return (float) Database::connect()->table('customers')->where('person_id', $personId)->get()->getRow()->points;
    }
}
