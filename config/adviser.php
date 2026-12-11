<?php

/*
 | The storefront adviser's AI (Admin -> AI Helper, 2026-12-06).
 |
 | Nothing secret lives here. The Claude API key is pasted by the owner on
 | the admin page and kept encrypted in the settings table (AdviserAi).
 */
return [

    // The Messages API, called through Laravel's Http facade (the server
    // cannot take a new Composer package).
    'api' => [
        'url'             => 'https://api.anthropic.com/v1',
        'version'         => '2026-10-21',
        'connect_timeout' => 5,
        // One model request per browser request, so this is the longest a
        // shopper's request waits on the model.
        'timeout'         => 20,
        'max_tokens'      => 4000,
        'effort'          => 'low',
    ],

    /*
     | The models the owner can choose from, cheapest first, with what they
     | cost in US dollars per million tokens (claude-api reference,
     | 2026-12-06). The daily cap is counted from these numbers, so a model
     | that is not in this table cannot be chosen.
     |
     | cache_read: what a re-read of her instructions costs. Haiku's is not
     | in the reference, so it is counted at the full input price: the cap
     | then errs on the safe side.
     | long_*: Haiku costs more when one request reads over 100,000 tokens.
     */
    'models' => [
        'claude-haiku-5-5' => [
            'name' => 'Claude Haiku 5.5', 'in' => 0.10, 'out' => 0.50, 'cache_read' => 0.10,
            'long_over' => 100000, 'long_in' => 0.50, 'long_out' => 2.50,
        ],
        'claude-sonnet-5-5' => ['name' => 'Claude Sonnet 5.5', 'in' => 2.00, 'out' => 10.00, 'cache_read' => 0.10],
        'claude-opus-5-5'   => ['name' => 'Claude Opus 5.5', 'in' => 4.00, 'out' => 20.00, 'cache_read' => 0.20],
        'claude-fable-5-2'  => ['name' => 'Claude Fable 5.2', 'in' => 8.00, 'out' => 40.00, 'cache_read' => 0.20],
    ],

    // Writing her instructions into the 5-minute cache costs this many
    // times the input price.
    'cache_write_factor' => 1.25,

    'limits' => [
        // Model requests one customer message may use (lookups included).
        'requests_per_message'      => 3,
        'messages_per_visitor_day'  => 30,
        'messages_per_conversation' => 20,
        // Model requests in flight across the whole shop.
        'in_flight'                 => 4,
        'message_chars'             => 500,
        // New visitor tokens one address may be given in a day. Loose: a
        // mobile carrier puts many shoppers behind one address.
        'new_visitors_per_ip_day'   => 100,
        'conversation_hours'        => 24,
        'keep_days'                 => 60,
    ],
];
