<?php

namespace App\Services;

use App\Models\CheckoutLead;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The query behind the Incomplete Orders admin page: which tab, matched by
 * name or phone, newest-seen first - and the status/note update staff make
 * on one row. The caller (IncompleteOrderController) calls
 * CheckoutLead::refreshOrdered() before list()/summary() run, so the tabs
 * below never miss a number that has since bought.
 */
class IncompleteOrderService
{
    private const PER_PAGE_DEFAULT = 20;
    private const PER_PAGE_MAX     = 100;

    /** The stretch the page's one line about reminder texts speaks of. */
    private const SMS_SUMMARY_DAYS = 30;

    public function list(string $tab, ?string $search, ?int $page, ?int $perPage): LengthAwarePaginator
    {
        $perPage = min(max($perPage ?: self::PER_PAGE_DEFAULT, 1), self::PER_PAGE_MAX);

        $query = $this->scoped(CheckoutLead::query(), $tab)->with(['orderedOrder', 'handler', 'user']);

        $this->applySearch($query, $search);

        return $query->orderByDesc('last_seen_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page ?: 1);
    }

    /**
     * `sms` is the reminder texts of the last SMS_SUMMARY_DAYS days: how many
     * went out, how many had their link opened, and how many of those
     * shoppers ordered afterwards (by any road - the text is not proven to be
     * the reason). A refused SMS reached nobody and is not counted.
     *
     * @return array{open: int, ordered: int, closed: int, all: int, sms: array{days: int, sent: int, opened: int, ordered: int}}
     */
    public function summary(): array
    {
        $texted = fn (): Builder => CheckoutLead::query()->texted()
            ->where('sms_sent_at', '>=', now()->subDays(self::SMS_SUMMARY_DAYS));

        return [
            'open'    => CheckoutLead::query()->open()->count(),
            'ordered' => CheckoutLead::query()->ordered()->count(),
            'closed'  => CheckoutLead::query()->closed()->count(),
            'all'     => CheckoutLead::query()->count(),
            'sms'     => [
                'days'    => self::SMS_SUMMARY_DAYS,
                'sent'    => $texted()->count(),
                'opened'  => $texted()->whereNotNull('sms_clicked_at')->count(),
                'ordered' => $texted()->whereNotNull('ordered_at')->whereColumn('ordered_at', '>=', 'sms_sent_at')->count(),
            ],
        ];
    }

    /** Sets status and/or note and stamps who touched it - never the capture fields (name/phone/basket/...). */
    public function update(CheckoutLead $lead, ?User $actor, array $data): CheckoutLead
    {
        $changes = ['handled_by' => $actor?->id];

        if (array_key_exists('status', $data)) {
            $changes['status'] = (int) $data['status'];
        }

        if (array_key_exists('note', $data)) {
            $note            = $data['note'] === null ? null : trim((string) $data['note']);
            $changes['note'] = $note === '' ? null : $note;
        }

        $lead->update($changes);

        return $lead->fresh(['orderedOrder', 'handler', 'user']);
    }

    private function scoped(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'ordered' => $query->ordered(),
            'closed'  => $query->closed(),
            'all'     => $query,
            default   => $query->open(),
        };
    }

    /**
     * name LIKE %term% always; when the term is digits once spaces/dashes/+
     * are stripped, also phone LIKE %digits% after dropping a leading 880 or
     * 0 - so "01712", "8801712" and "1712" all find the same number.
     */
    private function applySearch(Builder $query, ?string $search): void
    {
        $term = trim((string) $search);

        if ($term === '') {
            return;
        }

        $cleaned = preg_replace('/[\s\-+]+/', '', $term) ?? '';
        $phoneTerm = null;

        if ($cleaned !== '' && ctype_digit($cleaned)) {
            $phoneTerm = str_starts_with($cleaned, '880')
                ? substr($cleaned, 3)
                : (str_starts_with($cleaned, '0') ? substr($cleaned, 1) : $cleaned);
        }

        $query->where(function (Builder $query) use ($term, $phoneTerm) {
            $query->where('name', 'like', '%' . $term . '%');

            if ($phoneTerm !== null && $phoneTerm !== '') {
                $query->orWhere('phone', 'like', '%' . $phoneTerm . '%');
            }
        });
    }
}
