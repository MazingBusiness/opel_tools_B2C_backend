<?php

// Zoho Books (customer contacts + invoices). Separate OAuth client/refresh token from Zoho Payments.
// Sync is off until every value below is set. Values live in .env only.
return [
    'organization_id' => env('ZOHO_BOOKS_ORGANIZATION_ID'),
    'client_id' => env('ZOHO_BOOKS_CLIENT_ID'),
    'client_secret' => env('ZOHO_BOOKS_CLIENT_SECRET'),
    // Optional fallback. The connect flow (php artisan zoho:books-connect) stores the token encrypted in the database, which wins.
    'refresh_token' => env('ZOHO_BOOKS_REFRESH_TOKEN'),
    // Must match the Authorized Redirect URI in the Zoho API Console exactly.
    'redirect_uri' => env('ZOHO_BOOKS_REDIRECT_URI', 'https://api.opeltools.com/api/v1/zoho/books/oauth/callback'),
    'scopes' => 'ZohoBooks.contacts.CREATE,ZohoBooks.contacts.UPDATE,ZohoBooks.contacts.READ,ZohoBooks.settings.READ,ZohoBooks.invoices.CREATE,ZohoBooks.invoices.READ',
    // API name of the unique "Party Code" contact custom field, e.g. cf_party_code.
    'party_code_field' => env('ZOHO_BOOKS_PARTY_CODE_FIELD'),
    'account_id' => env('ACCOUNT_ID'),
    'accounts_base' => env('ZOHO_BOOKS_ACCOUNTS_BASE', 'https://accounts.zoho.in'),
    'api_base' => env('ZOHO_BOOKS_API_BASE', 'https://www.zohoapis.in/books/v3'),

    // Active Zoho Books tax IDs from docs/zoho_taxes.csv (GST12 / IGST12 are De active there, so excluded).
    'active_tax_rates' => [0, 5, 18, 28],
    'taxes' => [
        'intra' => [
            '0' => '2435622000000031195',   // GST0
            '5' => '2435622000000031201',   // GST5
            '18' => '2435622000000031213',  // GST18
            '28' => '2435622000000031219',  // GST28
        ],
        'inter' => [
            '0' => '2435622000000031105',   // IGST0
            '5' => '2435622000000031107',   // IGST5
            '18' => '2435622000000031111',  // IGST18
            '28' => '2435622000000031113',  // IGST28
        ],
    ],
];
