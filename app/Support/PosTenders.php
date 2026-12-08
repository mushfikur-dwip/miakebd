<?php

namespace App\Support;

use App\Enums\PosPaymentMethod;
use App\Libraries\AppLibrary;
use App\Models\Order;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The arithmetic of a till sale paid by more than one method, in one place.
 *
 * The till sends the parts as `pos_payments` rows: {method, amount, note}.
 * Ringing up and correcting a sale both validate them here (rules() for the
 * shape of each row, check() for what the rows mean together), store them
 * normalized, and print them with summary(). Every figure is rounded to two
 * decimals before it is compared, and "adds up" means within one paisa -
 * the same tolerance the cash ledger posts with.
 */
final class PosTenders
{
    // The methods a part can be paid by. Never SPLIT itself.
    public const METHODS = [
        PosPaymentMethod::CASH,
        PosPaymentMethod::CARD,
        PosPaymentMethod::MOBILE_BANKING,
        PosPaymentMethod::OTHER,
    ];

    /** The shape of each row; what the rows mean together is check(). */
    public static function rules(): array
    {
        return [
            'pos_payments'          => ['required', 'array'],
            'pos_payments.*'        => ['required', 'array'],
            'pos_payments.*.method' => ['required', 'integer', Rule::in(self::METHODS)],
            'pos_payments.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'pos_payments.*.note'   => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * Run after rules(): at least two parts, no method twice, each non-cash
     * part with the reference its method needs, the parts adding up to the
     * total, and - when the notes handed over matter - cash received not
     * below the cash part.
     */
    public static function check(Validator $validator, mixed $rows, float $total, mixed $received, bool $withReceived = true): void
    {
        if (!is_array($rows)) {
            return; // rules() has already refused it
        }
        $rows   = array_values(array_filter($rows, 'is_array'));
        $errors = $validator->errors();

        if (count($rows) < 2) {
            $errors->add('pos_payments', trans('all.message.pos_split_min_rows'));
        }

        $methods = array_map(fn(array $row) => (int) ($row['method'] ?? 0), $rows);
        if (count($methods) !== count(array_unique($methods))) {
            $errors->add('pos_payments', trans('all.message.pos_split_duplicate'));
        }

        foreach ($rows as $index => $row) {
            $note    = trim((string) ($row['note'] ?? ''));
            $missing = match ((int) ($row['method'] ?? 0)) {
                PosPaymentMethod::CARD           => preg_match('/^\d{4}$/', $note) ? null : 'pos_split_card_note',
                PosPaymentMethod::MOBILE_BANKING => $note === '' ? 'pos_split_mfs_note' : null,
                PosPaymentMethod::OTHER          => $note === '' ? 'pos_split_other_note' : null,
                default                          => null,
            };
            if ($missing) {
                $errors->add('pos_payments.' . $index . '.note', trans('all.message.' . $missing));
            }
        }

        $sum        = round(array_sum(array_map(fn(array $row) => round((float) ($row['amount'] ?? 0), 2), $rows)), 2);
        $difference = round($sum - round($total, 2), 2);
        if ($difference <= -0.01) {
            $errors->add('pos_payments', trans('all.message.pos_split_short', ['amount' => AppLibrary::currencyAmountFormat(-$difference)]));
        } elseif ($difference >= 0.01) {
            $errors->add('pos_payments', trans('all.message.pos_split_over', ['amount' => AppLibrary::currencyAmountFormat($difference)]));
        }

        if ($withReceived) {
            $cash = self::cashPortion(self::normalize($rows));
            if ($cash > 0 && (!is_numeric($received) || round((float) $received, 2) < $cash)) {
                $errors->add('pos_received_amount', trans('all.message.pos_split_received', ['amount' => AppLibrary::currencyAmountFormat($cash)]));
            }
        }
    }

    /**
     * The rows as they are stored and compared: known methods only, amounts
     * to two decimals, references trimmed (a cash part has none), in till
     * order - cash, card, MFS, other.
     *
     * @return array<int, array{method:int, amount:float, note:?string}>
     */
    public static function normalize(array $rows): array
    {
        $tenders = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $method = (int) ($row['method'] ?? 0);
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if (!in_array($method, self::METHODS, true) || $amount <= 0) {
                continue;
            }
            $note      = trim((string) ($row['note'] ?? ''));
            $tenders[] = [
                'method' => $method,
                'amount' => $amount,
                'note'   => $method === PosPaymentMethod::CASH || $note === '' ? null : $note,
            ];
        }
        usort($tenders, fn(array $a, array $b) => $a['method'] <=> $b['method']);

        return array_values($tenders);
    }

    /** "Cash 2589.00৳ + Card 3000.00৳ (1234)": how the sale was paid, for notes, receipts and alerts. */
    public static function summary(array $tenders): string
    {
        return implode(' + ', array_map(function (array $tender) {
            $text = trans('posPaymentMethod.' . $tender['method']) . ' ' . AppLibrary::currencyAmountFormat($tender['amount']);

            return blank($tender['note']) ? $text : $text . ' (' . $tender['note'] . ')';
        }, $tenders));
    }

    /** The part paid in notes - what the change due is worked out from. */
    public static function cashPortion(array $tenders): float
    {
        $cash = array_filter($tenders, fn(array $tender) => (int) $tender['method'] === PosPaymentMethod::CASH);

        return round(array_sum(array_column($cash, 'amount')), 2);
    }

    /** The same parts, however they were typed or ordered. */
    public static function same(array $a, array $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    /** "Split (Cash … + Card … (1234))" for a split sale, the plain method name otherwise. */
    public static function label(Order $order, ?string $locale = null): string
    {
        $name = trans('posPaymentMethod.' . $order->pos_payment_method, [], $locale);

        return $order->isSplit() && filled($order->pos_payment_note) ? $name . ' (' . $order->pos_payment_note . ')' : $name;
    }
}
