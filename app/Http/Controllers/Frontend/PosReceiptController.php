<?php

namespace App\Http\Controllers\Frontend;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Libraries\AppLibrary;
use App\Models\Order;
use App\Models\PosReceiptLink;
use App\Support\PosReceipt;
use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * /r/{secret}: the receipt of one till sale, for whoever holds the link from
 * its SMS AND knows the last four digits of the number it was sent to
 * (App\Support\PosReceipt decides who that is). The link opens a lock; the
 * digits, posted back to the same address, open the receipt.
 *
 * The address is the key, so this page is built to tell nobody what it is:
 * it is plain HTML with its style inline - no script, no image, no font, no
 * ad pixel, nothing fetched from anywhere - it sets no cookie and starts no
 * session (the route leaves the `web` group out), it is never cached or
 * indexed, and a tap on a link in it sends no Referer.
 *
 * A link that opens nothing gets the same answer whatever the reason - made
 * up, altered, destroyed, past its three days - so the answer says nothing
 * about which addresses ever existed. It is this page's own 404, never the
 * shop's, because the shop's pages carry the pixels.
 *
 * It shows the purchase and no way to reach the customer: no phone number,
 * address or e-mail. The shop's "Receipt footer text" - its exchange and
 * refund wording - is for the paper receipt and is not printed here.
 */
class PosReceiptController extends Controller
{
    private const ASK         = 'ask';
    private const RECEIPT     = 'receipt';
    private const CLOSED      = 'closed';
    private const LOCKED      = 'locked';
    private const UNAVAILABLE = 'unavailable';

    /**
     * Opening the link: the lock, and nothing of the sale. A chat app's link
     * preview, or whoever was forwarded the SMS, gets no further than this.
     */
    public function show(Request $request, #[\SensitiveParameter] string $token): Response
    {
        return $this->answer($token, function () use ($token) {
            $link = PosReceipt::find($token);

            return $link
                ? $this->page(self::ASK, 200, null, null, ['tries' => $link->triesLeft()])
                : $this->page(self::CLOSED, 404);
        });
    }

    /**
     * The lock's form: the last four digits of the number the SMS went to.
     * Right, and this one answer is the receipt - nothing is kept on the
     * phone, so the next visit is asked again. Wrong, and the link counts
     * it; the fifth wrong answer closes it for good.
     */
    public function unlock(Request $request, #[\SensitiveParameter] string $token): Response
    {
        return $this->answer($token, function () use ($request, $token) {
            $link = PosReceipt::find($token);
            if (!$link) {
                return $this->page(self::CLOSED, 404);
            }

            // Not four digits is a slip, not a guess: asked again, not counted.
            $typed = PosReceipt::typedKey($request->input('digits'));
            if ($typed === null) {
                return $this->page(self::ASK, 422, null, null, ['tries' => $link->triesLeft(), 'error' => 'format']);
            }

            if (PosReceipt::unlock($link, $typed)) {
                return $this->page(self::RECEIPT, 200, $link, $link->order);
            }

            return $link->triesLeft() > 0
                ? $this->page(self::ASK, 422, null, null, ['tries' => $link->triesLeft(), 'error' => 'wrong'])
                : $this->page(self::LOCKED, 404);
        });
    }

    /**
     * Runs one of the two answers above and turns any failure into the "try
     * again" page.
     *
     * @param \Closure(): Response $respond
     */
    private function answer(#[\SensitiveParameter] string $token, \Closure $respond): Response
    {
        try {
            return $respond();
        } catch (Throwable $exception) {
            // Deliberately NOT report($exception) and not rethrown. A logged
            // exception carries its stack trace, a trace prints the first
            // fifteen characters of every text argument, and the secret -
            // sixteen characters - is an argument all the way down from
            // here. One line, without a trace, is what goes on record.
            Log::error('Receipt page failed: ' . get_class($exception) . ': '
                . str_replace([$token, (string) PosReceipt::tokenIn($token)], '[receipt link]', $exception->getMessage())
                . ' at ' . basename($exception->getFile()) . ':' . $exception->getLine());

            // Not "closed": the link is still good, and a database that
            // dropped out for a moment is back by the next tap.
            return $this->page(self::UNAVAILABLE, 503);
        }
    }

    /**
     * The answer for an address that only looks like a receipt's - "/R/...",
     * "//r/..." - which the route does not take. See the fallback in
     * routes/web.php.
     */
    public function closed(): Response
    {
        return $this->page(self::CLOSED, 404);
    }

    /**
     * @param array{tries?: int, error?: string} $lock what the lock says: tries left, and what was wrong with the last answer
     */
    private function page(string $state, int $status, ?PosReceiptLink $link = null, ?Order $order = null, array $lock = []): Response
    {
        // What lets the inline <style> through a policy that allows nothing else.
        $nonce = base64_encode(random_bytes(16));

        $response = response()->view('receipt', [
            'nonce'   => $nonce,
            'state'   => $state,
            'shop'    => $this->shop($order),
            'receipt' => $state === self::RECEIPT ? $this->receipt($link, $order) : null,
            'days'    => PosReceipt::VALID_DAYS,
            'tries'   => (int) ($lock['tries'] ?? PosReceipt::MAX_WRONG_TRIES),
            'error'   => (string) ($lock['error'] ?? ''),
            'most'    => PosReceipt::MAX_WRONG_TRIES,
        ], $status);

        $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        // object-src is spelled out so SecurityHeaders adds nothing of its own.
        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'none'",
            "style-src 'nonce-{$nonce}'",
            "img-src 'self'",
            "object-src 'none'",
            "base-uri 'none'",
            // The lock's form may post its digits back to this site and
            // nowhere else; no other page here has a form at all.
            $state === self::ASK ? "form-action 'self'" : "form-action 'none'",
            "frame-ancestors 'none'",
        ]));
        if ($status === 503) {
            $response->headers->set('Retry-After', '60');
        }

        return $response;
    }

    /**
     * The shop as the paper receipt names it. The branch's own address when
     * it has one, because that is where the customer was.
     *
     * Never throws: the "try again" page is shown exactly when the database
     * cannot be read, and it still needs a name over it.
     *
     * @return array{name: string, branch: string, address: string, phone: string, tel: string, host: string, home: string}
     */
    private function shop(?Order $order): array
    {
        try {
            $company = (array) Settings::group('company')->all();
            $outlet  = $order?->outlet;
        } catch (Throwable) {
            $company = [];
            $outlet  = null;
        }

        $home  = rtrim((string) config('app.url'), '/');
        $phone = trim(($company['company_calling_code'] ?? '') . ' ' . ($company['company_phone'] ?? ''));

        return [
            'name'    => (string) (($company['company_name'] ?? '') ?: config('app.name')),
            'branch'  => (string) ($outlet?->name ?? ''),
            'address' => $this->spaced((string) (($outlet?->address ?? '') ?: ($company['company_address'] ?? ''))),
            'phone'   => $phone,
            'tel'     => (string) preg_replace('/[^0-9+]/', '', $phone),
            'host'    => (string) preg_replace('/^www[.]/', '', (string) parse_url($home, PHP_URL_HOST)),
            'home'    => $home . '/',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(PosReceiptLink $link, Order $order): array
    {
        $order->load('orderProducts.product', 'user');

        $lines = $order->orderProducts->sortBy('id')->map(fn ($line) => [
            'name'      => (string) ($line->product?->name ?? ''),
            'variation' => (string) ($line->variation_names ?? ''),
            'quantity'  => abs((int) $line->quantity),
            'price'     => AppLibrary::currencyAmountFormat($line->price),
            'amount'    => AppLibrary::currencyAmountFormat($line->subtotal),
        ])->values()->all();

        $placed = $order->order_datetime ?: $order->created_at;

        return [
            'invoice'   => (string) $order->order_serial_no,
            'date'      => $placed->format('d M Y'),
            'time'      => $placed->format('h:i A'),
            'customer'  => (string) ($order->user?->name ?? ''),
            // A till sale is only ever taken back by Reverse (PosSaleService),
            // which cancels it. The lines stay listed, under a notice.
            'cancelled' => in_array((int) $order->status, [OrderStatus::CANCELED, OrderStatus::REJECTED], true),
            'lines'     => $lines,
            'subtotal'  => AppLibrary::currencyAmountFormat($order->subtotal),
            'tax'       => (float) $order->tax > 0 ? AppLibrary::currencyAmountFormat($order->tax) : '',
            'discount'  => (float) $order->discount > 0 ? AppLibrary::currencyAmountFormat($order->discount) : '',
            'rounding'  => (float) ($order->rounding ?? 0) > 0 ? AppLibrary::currencyAmountFormat($order->rounding) : '',
            'total'     => AppLibrary::currencyAmountFormat($order->total),
            'paid_by'   => $order->pos_payment_method ? trans('posPaymentMethod.' . $order->pos_payment_method) : '',
            // Each part of a split by its method and amount. The card digits
            // and transaction ids the till notes beside them stay in the shop.
            'parts'     => $order->isSplit() ? array_map(fn (array $part) => [
                'method' => trans('posPaymentMethod.' . $part['method']),
                'amount' => AppLibrary::currencyAmountFormat($part['amount']),
            ], $order->tenders()) : [],
            'closes'    => $link->expires_at->format('d M Y, h:i A'),
        ];
    }

    /** "Level 1,Ramc" -> "Level 1, Ramc", as the paper receipt prints it. */
    private function spaced(string $address): string
    {
        return trim((string) preg_replace('/\s*,\s*/', ', ', $address));
    }
}
