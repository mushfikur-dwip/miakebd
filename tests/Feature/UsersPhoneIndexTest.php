<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * users.phone backs every CheckoutLead phone lookup
 * (CheckoutLead::purchasesOnForms(), the admin Incomplete Orders list, and
 * checkout-leads:notify) - see 2026_11_23_100003_add_phone_index_to_users_table.
 * Nothing exercises the index's effect on a query plan here, just that the
 * migration actually leaves it behind.
 */
class UsersPhoneIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_users_phone_has_an_index_after_migrating(): void
    {
        $this->assertTrue(Schema::hasIndex('users', ['phone']));
    }
}
