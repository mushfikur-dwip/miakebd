<?php

namespace App\Enums;

interface PosPaymentMethod
{
     const CASH           = 5;
     const CARD           = 10;
     const MOBILE_BANKING = 15;
     const OTHER          = 20;
     // Paid by more than one of the above; the parts are the order's
     // pos_payments rows (see App\Support\PosTenders).
     const SPLIT          = 25;
}
