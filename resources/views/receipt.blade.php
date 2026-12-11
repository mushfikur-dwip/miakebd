{{--
    A till sale's receipt, reached from the link in its SMS. The link opens
    the lock ($state "ask"), which asks for the last four digits of the
    customer's number; the right digits get the receipt ("receipt"), the
    fifth wrong answer the notice that the link is now shut ("locked"). Every
    link that opens nothing gets one answer ("closed"), and a receipt that
    could not be read just now a request to try again ("unavailable").
    See
    PosReceiptController for why this page stands alone: the address is the
    key, so NOTHING may be added here that is fetched from anywhere or that
    runs - no script, stylesheet, font, image, icon or ad pixel. The policy
    the controller sends would block it, and PosReceiptLinkTest fails on it.
--}}
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    {{-- Stops a phone turning the invoice number into a number to call. --}}
    <meta name="format-detection" content="telephone=no">
    <meta name="theme-color" content="#FAF6F2">
    <title>{{ in_array($state, ['closed', 'locked'], true) ? 'Receipt link closed' : 'Receipt' }} · {{ $shop['name'] }}</title>
    <style nonce="{{ $nonce }}">
        :root {
            --ink: #312820;
            --text: #746761;
            --muted: #A79B96;
            --line: #E6D9D2;
            --rose: #C15246;
            --rose-dark: #993D33;
            --cream: #FAF6F2;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        html { -webkit-text-size-adjust: 100%; }

        body {
            background: var(--cream);
            color: var(--ink);
            font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans Bengali", sans-serif;
            padding: 20px 12px 40px;
            -webkit-font-smoothing: antialiased;
        }

        .sheet {
            max-width: 420px;
            margin: 0 auto;
            padding: 30px 22px 24px;
            background: #fff;
            border: 1px solid var(--line);
            border-radius: 16px;
            box-shadow: 0 14px 34px -20px rgba(49, 40, 32, .4);
        }

        .brand { text-align: center; }

        .mark {
            font-size: 26px;
            line-height: 1;
            font-weight: 800;
            letter-spacing: .3em;
            padding-left: .3em;
            text-transform: uppercase;
        }

        .rule { display: flex; align-items: center; justify-content: center; gap: 8px; margin: 14px 0 12px; }
        .rule i { width: 40px; border-top: 1px solid var(--rose); }
        .rule b { width: 6px; height: 6px; border: 1px solid var(--rose); transform: rotate(45deg); }

        .where {
            max-width: 300px;
            margin: 0 auto;
            font-size: 10.5px;
            line-height: 1.55;
            font-weight: 600;
            letter-spacing: .12em;
            text-transform: uppercase;
            color: var(--text);
            text-wrap: balance;
        }

        .where b { display: block; color: var(--ink); letter-spacing: .18em; }

        .support {
            display: inline-flex;
            align-items: center;
            margin-top: 12px;
            border: 1px solid var(--ink);
            border-radius: 999px;
            font-weight: 700;
            white-space: nowrap;
        }

        .support span {
            padding: 4px 9px 4px 11px;
            border-right: 1px solid var(--ink);
            font-size: 9px;
            letter-spacing: .16em;
            text-transform: uppercase;
        }

        .support a { padding: 4px 11px 4px 9px; font-size: 13px; color: inherit; text-decoration: none; }

        .title {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 22px 0 12px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .28em;
            text-transform: uppercase;
        }

        .title i { flex: 1; border-top: 1px solid var(--ink); }

        .cancelled {
            margin-bottom: 12px;
            padding: 10px 12px;
            border: 1px solid #E7B4AE;
            border-radius: 10px;
            background: #FDF1EF;
            color: #8F2D22;
            font-size: 13px;
        }

        .rows div { display: flex; justify-content: space-between; gap: 16px; padding: 3px 0; }

        .rows dt {
            flex: none;
            font-size: 10.5px;
            line-height: 20px;
            font-weight: 600;
            letter-spacing: .1em;
            text-transform: uppercase;
            color: var(--text);
        }

        .rows dd {
            font-size: 13px;
            font-weight: 700;
            text-align: right;
            font-variant-numeric: tabular-nums;
            overflow-wrap: anywhere;
        }

        table { width: 100%; margin-top: 14px; border-collapse: collapse; }

        th {
            padding: 7px 0;
            border-top: 1px solid var(--ink);
            border-bottom: 1px solid var(--ink);
            font-size: 9.5px;
            font-weight: 800;
            letter-spacing: .14em;
            text-transform: uppercase;
            text-align: left;
        }

        td { padding: 10px 0; vertical-align: top; border-bottom: 1px dashed var(--line); font-size: 13px; }

        tbody tr:last-child td { border-bottom: 0; }

        .q { width: 36px; font-weight: 800; font-variant-numeric: tabular-nums; }

        th.a, td.a { padding-left: 12px; text-align: right; white-space: nowrap; }
        td.a { font-weight: 700; font-variant-numeric: tabular-nums; }

        td b { display: block; font-weight: 600; line-height: 1.35; overflow-wrap: anywhere; }
        td small { display: block; margin-top: 2px; font-size: 11.5px; color: var(--text); }

        .sums { padding-top: 9px; border-top: 1px solid var(--ink); }
        .sums dd { font-weight: 600; }

        .total {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin: 8px 0 10px;
            padding: 10px 0;
            border-top: 1px solid var(--ink);
            border-bottom: 3px double var(--ink);
        }

        .total span { font-size: 12px; font-weight: 800; letter-spacing: .2em; text-transform: uppercase; }
        .total b { font-size: 21px; line-height: 1.2; font-weight: 800; font-variant-numeric: tabular-nums; }

        .thanks { margin-top: 16px; padding-top: 18px; border-top: 1px dashed var(--muted); text-align: center; }

        .thanks .ty {
            font-size: 13px;
            font-weight: 800;
            letter-spacing: .35em;
            padding-left: .35em;
            text-transform: uppercase;
        }

        .thanks .again {
            margin-top: 3px;
            font-size: 10px;
            font-weight: 600;
            letter-spacing: .2em;
            padding-left: .2em;
            text-transform: uppercase;
            color: var(--text);
        }

        .online {
            display: block;
            max-width: 240px;
            margin: 14px auto 0;
            padding: 9px 12px;
            border: 1px solid var(--ink);
            border-radius: 8px;
            color: inherit;
            text-decoration: none;
        }

        .online span {
            display: block;
            font-size: 8.5px;
            font-weight: 700;
            letter-spacing: .2em;
            padding-left: .2em;
            text-transform: uppercase;
        }

        .online b { display: block; margin-top: 2px; font-size: 16px; font-weight: 800; letter-spacing: .08em; }

        .closes {
            max-width: 420px;
            margin: 16px auto 0;
            padding: 0 10px;
            font-size: 12px;
            line-height: 1.55;
            color: var(--text);
            text-align: center;
            text-wrap: pretty;
        }

        .closes b { color: var(--ink); white-space: nowrap; }

        .closed { padding: 26px 4px 6px; text-align: center; }

        .closed .tag {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 999px;
            background: #FDF1EF;
            color: var(--rose-dark);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .18em;
            text-transform: uppercase;
        }

        .closed h1 { margin: 14px 0 10px; font-size: 21px; line-height: 1.25; font-weight: 800; text-wrap: balance; }
        .closed p { margin-top: 8px; font-size: 14px; color: var(--text); text-wrap: pretty; }
        .closed p a { color: var(--ink); font-weight: 700; white-space: nowrap; }

        .closed .go {
            display: inline-block;
            margin-top: 20px;
            padding: 11px 22px;
            border-radius: 999px;
            background: var(--rose);
            color: #fff;
            font-size: 14px;
            font-weight: 700;
            text-decoration: none;
        }

        /* The lock: the last four digits of the customer's number. */
        .lock form { margin-top: 20px; }

        .lock label {
            display: block;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .18em;
            text-transform: uppercase;
            color: var(--text);
        }

        .lock input {
            display: block;
            width: 100%;
            max-width: 220px;
            margin: 8px auto 0;
            /* The letter-spacing trails the last digit; the left padding evens it out. */
            padding: 12px 10px 12px calc(10px + .4em);
            border: 1px solid var(--ink);
            border-radius: 12px;
            background: #fff;
            color: var(--ink);
            font: inherit;
            font-size: 28px;
            line-height: 1.2;
            font-weight: 800;
            letter-spacing: .4em;
            text-align: center;
            font-variant-numeric: tabular-nums;
        }

        .lock input::placeholder { color: var(--line); }

        .lock button {
            display: inline-block;
            margin-top: 16px;
            padding: 12px 26px;
            border: 0;
            border-radius: 999px;
            background: var(--rose);
            color: #fff;
            font: inherit;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
        }

        .lock .wrong {
            margin-top: 16px;
            padding: 10px 12px;
            border: 1px solid #E7B4AE;
            border-radius: 10px;
            background: #FDF1EF;
            color: #8F2D22;
            font-size: 13px;
        }

        .lock .wrong span { display: block; }

        .lock .note { margin-top: 18px; font-size: 12px; }

        a:focus-visible,
        input:focus-visible,
        button:focus-visible { outline: 2px solid var(--rose-dark); outline-offset: 3px; }

        @media print {
            body { background: #fff; padding: 0; }
            .sheet { max-width: none; border: 0; border-radius: 0; box-shadow: none; }
            .closes { display: none; }
        }
    </style>
</head>

<body>
    <main class="sheet">
        <header class="brand">
            <p class="mark">{{ $shop['name'] }}</p>
            <div class="rule" aria-hidden="true"><i></i><b></b><i></i></div>
            @if ($shop['branch'] !== '' || $shop['address'] !== '')
                <p class="where">
                    @if ($shop['branch'] !== '')
                        <b>{{ $shop['branch'] }}</b>
                    @endif
                    {{ $shop['address'] }}
                </p>
            @endif
            @if ($shop['phone'] !== '')
                <p class="support"><span>Support</span><a href="tel:{{ $shop['tel'] }}">{{ $shop['phone'] }}</a></p>
            @endif
        </header>

        @if ($receipt)
            <h1 class="title"><i></i>Receipt<i></i></h1>

            @if ($receipt['cancelled'])
                <p class="cancelled"><strong>This sale was cancelled.</strong> It is kept here as a record and is not a valid receipt.</p>
            @endif

            <dl class="rows">
                <div>
                    <dt>Invoice</dt>
                    <dd>#{{ $receipt['invoice'] }}</dd>
                </div>
                <div>
                    <dt>Date</dt>
                    <dd>{{ $receipt['date'] }} · {{ $receipt['time'] }}</dd>
                </div>
                @if ($receipt['customer'] !== '')
                    <div>
                        <dt>Customer</dt>
                        <dd>{{ $receipt['customer'] }}</dd>
                    </div>
                @endif
            </dl>

            <table>
                <thead>
                    <tr>
                        <th scope="col" class="q">Qty</th>
                        <th scope="col">Item</th>
                        <th scope="col" class="a">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($receipt['lines'] as $line)
                        <tr>
                            <td class="q">{{ $line['quantity'] }}</td>
                            <td>
                                <b>{{ $line['name'] }}</b>
                                @if ($line['variation'] !== '')
                                    <small>{{ $line['variation'] }}</small>
                                @endif
                                <small>{{ $line['quantity'] }} × {{ $line['price'] }}</small>
                            </td>
                            <td class="a">{{ $line['amount'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <dl class="rows sums">
                <div>
                    <dt>Subtotal</dt>
                    <dd>{{ $receipt['subtotal'] }}</dd>
                </div>
                @if ($receipt['tax'] !== '')
                    <div>
                        <dt>Tax</dt>
                        <dd>{{ $receipt['tax'] }}</dd>
                    </div>
                @endif
                @if ($receipt['discount'] !== '')
                    <div>
                        <dt>Discount</dt>
                        <dd>− {{ $receipt['discount'] }}</dd>
                    </div>
                @endif
                @if (($receipt['rounding'] ?? '') !== '')
                    <div>
                        <dt>Adjustment</dt>
                        <dd>+ {{ $receipt['rounding'] }}</dd>
                    </div>
                @endif
            </dl>

            <p class="total"><span>Total</span><b>{{ $receipt['total'] }}</b></p>

            @if ($receipt['paid_by'] !== '')
                <dl class="rows">
                    <div>
                        <dt>Paid by</dt>
                        <dd>{{ $receipt['paid_by'] }}</dd>
                    </div>
                    @foreach ($receipt['parts'] as $part)
                        <div>
                            <dt>{{ $part['method'] }}</dt>
                            <dd>{{ $part['amount'] }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endif

            <footer class="thanks">
                <p class="ty">Thank you</p>
                <p class="again">Please come again</p>
                @if ($shop['host'] !== '')
                    <a class="online" href="{{ $shop['home'] }}"><span>Order online anytime</span><b>{{ $shop['host'] }}</b></a>
                @endif
            </footer>
        @elseif ($state === 'unavailable')
            <section class="closed">
                <p class="tag">Please try again</p>
                <h1>This receipt cannot be shown right now</h1>
                <p>Nothing is wrong with your link. Please open it again in a minute.</p>
            </section>
        @elseif ($state === 'ask')
            {{-- The lock. Nothing of the sale is on this page, and not a
                 digit of the number it waits for. The form names no address:
                 it posts back to the one it is on. --}}
            <section class="closed lock">
                <p class="tag">Private receipt</p>
                <h1>Confirm this is your receipt</h1>
                <p>Enter the last 4 digits of your mobile number.</p>
                <p lang="bn">আপনার মোবাইল নম্বরের শেষ ৪ ডিজিট দিন।</p>
                @if ($error === 'wrong')
                    <p class="wrong" role="alert">
                        <strong>That number does not match.</strong> {{ $tries }} {{ $tries === 1 ? 'try' : 'tries' }} left.
                        <span lang="bn">নম্বরটি মেলেনি। আবার চেষ্টা করুন।</span>
                    </p>
                @elseif ($error === 'format')
                    <p class="wrong" role="alert">
                        Please enter exactly 4 digits.
                        <span lang="bn">ঠিক ৪টি সংখ্যা লিখুন।</span>
                    </p>
                @endif
                <form method="post" autocomplete="off">
                    <label for="digits">Last 4 digits</label>
                    <input id="digits" name="digits" type="text" inputmode="numeric" pattern="[0-9০-৯]{4}" maxlength="4"
                        autocomplete="off" required autofocus placeholder="••••">
                    <button type="submit">Show my receipt</button>
                </form>
                <p class="note">After {{ $most }} wrong tries this link closes for good, so that nobody else can open your receipt.</p>
            </section>
        @else
            <section class="closed">
                @if ($state === 'locked')
                    <p class="tag">Link locked</p>
                    <h1>This receipt link is locked</h1>
                    <p>The wrong number was entered {{ $most }} times, so this link has closed for good to keep the purchase private.</p>
                @else
                    <p class="tag">Link closed</p>
                    <h1>This receipt link is closed</h1>
                    <p>Receipt links open for {{ $days }} days after a purchase, then close on their own so that your purchase stays private.</p>
                @endif
                <p>
                    Your purchase is still on record at the shop.
                    @if ($shop['phone'] !== '')
                        For a copy of the receipt, call <a href="tel:{{ $shop['tel'] }}">{{ $shop['phone'] }}</a> or visit us.
                    @else
                        For a copy of the receipt, visit us.
                    @endif
                </p>
                @if ($shop['host'] !== '')
                    <a class="go" href="{{ $shop['home'] }}">Visit {{ $shop['host'] }}</a>
                @endif
            </section>
        @endif
    </main>

    @if ($receipt)
        <p class="closes">This private link closes on <b>{{ $receipt['closes'] }}</b>. Save a screenshot if you need it later. Your purchase stays on record at the shop.</p>
    @endif
</body>

</html>
