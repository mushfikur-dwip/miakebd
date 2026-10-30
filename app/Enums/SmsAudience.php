<?php

namespace App\Enums;

/**
 * Who a "Customer Message" campaign is sent to: the whole customer list, or
 * one of the Customer Follow-up page's four groups. What each group means
 * belongs to FollowUpGroup/CustomerFollowUpService - this just adds "all" to
 * that list of choices for the campaign API.
 */
interface SmsAudience
{
    const ALL = 'all';

    const LIST = [
        self::ALL,
        FollowUpGroup::LAPSED_7,
        FollowUpGroup::LAPSED_14,
        FollowUpGroup::LAPSED_30,
        FollowUpGroup::REGULAR,
    ];
}
