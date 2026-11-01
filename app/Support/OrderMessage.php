<?php

namespace App\Support;

use App\Models\Order;
use App\Models\User;

/**
 * Fills {name}/{order}/{link} into the templates every order-status message
 * (SMS, mail, push) is stored as. {name} is only the customer's first name
 * (firstName()) - an SMS alert has little room left once it already carries
 * an order number and a link - and comes back empty when no user is passed.
 * An anonymous till sale is booked to the seeded "Walking Customer" user row,
 * so its {name} is "Walking", not empty.
 */
final class OrderMessage
{
    public static function fill(?string $template, Order $order, ?User $user): string
    {
        return strtr((string) $template, [
            '{name}'  => self::firstName($user?->name),
            '{order}' => (string) $order->order_serial_no,
            '{link}'  => ReviewLink::url($order),
        ]);
    }

    /**
     * The first word of the name, after any leading Md./Mst./Mohd./Mr./Mrs./
     * Ms./Dr./Sk. (dot optional, any case) - "Md. Rahim Uddin" is greeted as
     * Rahim, not "Md.". The last word is never dropped, so a name that is only
     * "Md." stays "Md."; null or blank gives ''.
     */
    public static function firstName(?string $name): string
    {
        $words = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);

        while (count($words) > 1 && preg_match('/^(md|mst|mohd|mrs?|ms|dr|sk)\.?$/i', $words[0])) {
            array_shift($words);
        }

        return $words[0] ?? '';
    }
}
