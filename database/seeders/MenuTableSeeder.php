<?php

namespace Database\Seeders;

use App\Libraries\AppLibrary;
use App\Models\Menu;
use Illuminate\Database\Seeder;


class MenuTableSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * @return void
     */
    public function run()
    {
        $menus = [
            [
                'name'       => 'Dashboard',
                'language'   => 'dashboard',
                'url'        => 'dashboard',
                'icon'       => 'lab lab-line-dashboard',
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now()
            ],

            [
                'name'       => 'Product & Stock',
                'language'   => 'product_and_stock',
                'url'        => '#',
                'icon'       => 'lab lab-item',
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
                'children'   => [
                    [
                        'name'       => 'Products',
                        'language'   => 'products',
                        'url'        => 'products',
                        'icon'       => 'lab lab-line-items',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],
                    [
                        'name'       => 'Customer Searches',
                        'language'   => 'customer_searches',
                        'url'        => 'customer-searches',
                        'icon'       => 'lab lab-line-search',
                        'priority'   => 99,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Purchase',
                        'url'        => 'purchase',
                        'language'   => 'purchase',
                        'icon'       => 'lab lab-line-add-purchase',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Damages',
                        'url'        => 'damages',
                        'language'   => 'damages',
                        'icon'       => 'lab lab-line-addons',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Stock',
                        'url'        => 'stock',
                        'language'   => 'stock',
                        'icon'       => 'lab lab-line-stock',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Reviews',
                        'url'        => 'reviews',
                        'language'   => 'reviews',
                        'icon'       => 'lab lab-line-rating-star',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    // Every product with one special price box, and the
                    // one-click price change. Last of the section's rows, where
                    // 2026_11_16_000004 puts it on an existing install.
                    [
                        'name'       => 'Price Sheet',
                        'language'   => 'price_sheet',
                        'url'        => 'price-sheet',
                        'icon'       => 'lab lab-fill-offers',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]
                ]
            ],
            [
                'name'       => 'Pos & Orders',
                'language'   => 'pos_and_orders',
                'url'        => '#',
                'icon'       => 'lab lab-pos',
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
                'children'   => [
                    [
                        'name'       => 'POS',
                        'url'        => 'pos',
                        'language'   => 'pos',
                        'icon'       => 'lab lab-line-pos',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],
                    [
                        'name'       => 'POS Orders',
                        'language'   => 'pos_orders',
                        'url'        => 'pos-orders',
                        'icon'       => 'lab lab-line-push-notification',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Cash Calculation',
                        'language'   => 'cash_calculation',
                        'url'        => 'cash-calculation',
                        'icon'       => 'lab lab-line-transactions',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Online Orders',
                        'language'   => 'online_orders',
                        'url'        => 'online-orders',
                        'icon'       => 'lab lab-line-online-orders',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],
                    // The Incomplete Orders worklist: abandoned checkouts, sat
                    // beside Online Orders. See
                    // 2026_11_23_100002_add_incomplete_orders_permission_and_menu.php.
                    [
                        'name'       => 'Incomplete Orders',
                        'language'   => 'incomplete_orders',
                        'url'        => 'incomplete-orders',
                        'icon'       => 'lab lab-line-online-orders',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],
                    [
                        'name'       => 'Return Orders',
                        'language'   => 'return_orders',
                        'url'        => 'return-orders',
                        'icon'       => 'lab lab-line-order-setup',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],
                    [
                        'name'       => 'Return And Refunds',
                        'language'   => 'return_and_refunds',
                        'url'        => 'return-and-refunds',
                        'icon'       => 'lab lab-line-3d-rotate',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ]
                ],
            ],
            [
                'name'       => 'Promo',
                'language'   => 'promo',
                'url'        => '#',
                'icon'       => 'lab ',
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
                'children'   => [
                    [
                        'name'       => 'Coupons',
                        'language'   => 'coupons',
                        'url'        => 'coupons',
                        'icon'       => 'lab lab-line-coupon',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],
                    [
                        'name'       => 'Promotions',
                        'language'   => 'promotions',
                        'url'        => 'promotions',
                        'icon'       => 'lab lab-line-promotion',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],
                    [
                        'name'       => 'Product Sections',
                        'language'   => 'product_sections',
                        'url'        => 'product-sections',
                        'icon'       => 'lab lab-line-product-section',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],
                    [
                        'name'       => 'Campaigns',
                        'language'   => 'campaigns',
                        'url'        => 'campaigns',
                        'icon'       => 'lab lab-line-promotion',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ]
                ]
            ],
            [
                'name'       => 'Communications',
                'language'   => 'communications',
                'url'        => '#',
                'icon'       => 'lab ',
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
                'children'   => [
                    [
                        'name'       => 'Push Notifications',
                        'language'   => 'push_notifications',
                        'url'        => 'push-notifications',
                        'icon'       => 'lab lab-line-notification-alert',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],
                    [
                        'name'       => 'Subscribers',
                        'language'   => 'subscribers',
                        'url'        => 'subscribers',
                        'icon'       => 'lab lab-line-social',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ]
                ]
            ],
            [
                'name'       => 'Users',
                'language'   => 'users',
                'url'        => '#',
                'icon'       => 'lab ',
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
                'children'   => [
                    [
                        'name'       => 'Administrators',
                        'language'   => 'administrators',
                        'url'        => 'administrators',
                        'icon'       => 'lab lab-line-administrator',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Customers',
                        'language'   => 'customers',
                        'url'        => 'customers',
                        'icon'       => 'lab lab-line-cunstomers',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Customer Follow-up',
                        'language'   => 'customer_follow_up',
                        'url'        => 'customer-follow-up',
                        'icon'       => 'lab lab-line-cunstomers',
                        'priority'   => 102,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    // What customers saved on the website, and the wishes
                    // staff note down by hand. Priority 101 keeps it up with
                    // the other customer tools (2026_11_16_000004).
                    [
                        'name'       => 'Wishlist Box',
                        'language'   => 'wishlist_box',
                        'url'        => 'wishlist-box',
                        'icon'       => 'lab lab-line-heart',
                        'priority'   => 101,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Employees',
                        'language'   => 'employees',
                        'url'        => 'employees',
                        'icon'       => 'lab lab-line-users',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Attendance',
                        'language'   => 'attendance',
                        'url'        => 'attendance',
                        'icon'       => 'lab lab-line-calendar',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                ]
            ],
            [
                'name'       => 'Accounts',
                'language'   => 'accounts',
                'url'        => '#',
                'icon'       => 'lab ',
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
                'children'   => [
                    [
                        'name'       => 'Transactions',
                        'language'   => 'transactions',
                        'url'        => 'transactions',
                        'icon'       => 'lab lab-line-transactions',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ]
                ]
            ],
            [
                'name'       => 'Reports',
                'language'   => 'reports',
                'url'        => '#',
                'icon'       => 'lab ',
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
                'children'   => [
                    [
                        'name'       => 'Sales Report',
                        'language'   => 'sales_report',
                        'url'        => 'sales-report',
                        'icon'       => 'lab lab-line-sales-report',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],
                    [
                        'name'       => 'Store Sales Report',
                        'language'   => 'store_sales_report',
                        'url'        => 'store-sales-report',
                        'icon'       => 'lab lab-line-sales-report',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()

                    ],

                    [
                        'name'       => 'Products Report',
                        'language'   => 'products_report',
                        'url'        => 'products-report',
                        'icon'       => 'lab lab-line-items-report',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Credit Balance Report',
                        'language'   => 'credit_balance_report',
                        'url'        => 'credit-balance-report',
                        'icon'       => 'lab lab-line-report',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]

                ]
            ],
            [
                'name'       => 'Blog',
                'language'   => 'blog',
                'url'        => '#',
                'icon'       => 'lab lab-line-page',
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
                'children'   => [
                    [
                        'name'       => 'All Posts',
                        'language'   => 'blog_posts',
                        'url'        => 'blog',
                        'icon'       => 'lab lab-line-page',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    [
                        'name'       => 'Blog Categories',
                        'language'   => 'blog_categories',
                        'url'        => 'blog-categories',
                        'icon'       => 'lab lab-line-category',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    // Was only in migration 2026_08_01_100002, which returns
                    // early when `permissions` is empty — so a fresh
                    // `migrate:fresh --seed` created the route and API but no
                    // sidebar link to reach Concerns & Tags.
                    [
                        'name'       => 'Concerns & Tags',
                        'language'   => 'blog_tags',
                        'url'        => 'blog-tags',
                        'icon'       => 'lab lab-line-tag',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]
                ]
            ],
            [
                'name'       => 'Setup',
                'language'   => 'setup',
                'url'        => '#',
                'icon'       => 'lab ',
                'priority'   => 100,
                'status'     => 1,
                'created_at' => now(),
                'updated_at' => now(),
                'children'   => [
                    [
                        'name'       => 'Settings',
                        'language'   => 'settings',
                        'url'        => 'settings',
                        'icon'       => 'lab lab-line-settings',
                        'priority'   => 100,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ],
                    // The storefront mascot's switch, name, greeting and
                    // counters. Existing installs get this row from
                    // 2026_12_05_000002_add_ai_helper_menu.
                    [
                        'name'       => 'AI Helper',
                        'language'   => 'ai_helper',
                        'url'        => 'ai-helper',
                        'icon'       => 'fa-solid fa-wand-magic-sparkles',
                        'priority'   => 99,
                        'status'     => 1,
                        'created_at' => now(),
                        'updated_at' => now()
                    ]
                ]
            ]
        ];

        Menu::insert(AppLibrary::associativeToNumericArrayBuilder($menus));
    }
}
