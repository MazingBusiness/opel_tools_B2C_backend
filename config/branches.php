<?php

/*
| Fulfilment branches. Keys match product_warehouses.warehouse_code.
| `short` prefixes sub-order, challan and invoice numbers (SO/KOL/…).
| b2b_warehouse_id is the id the B2B order-item API expects (confirmed by B2B
| 2026-11-22; .env can override). stock_key is the column in the B2B stock API.
| `zoho_location_id` is the Zoho Books location for that warehouse. GSTIN comes later.
| `pincode` is the dispatch pincode used for Delhivery shipping quotes; the
| defaults are placeholders until the client
| confirms the real warehouse pincodes. `delhivery_pickup` is the warehouse name
| exactly as registered in the client's Delhivery panel; shipments are refused
| while it is empty or the pincode is a placeholder.
*/

return [
    'KOLKATA' => [
        'name' => 'Kolkata',
        'short' => 'KOL',
        'state' => 'West Bengal',
        'b2b_warehouse_id' => (int) (env('B2B_WAREHOUSE_ID_KOLKATA') ?: 1),
        'zoho_location_id' => (string) env('ZOHO_LOCATION_ID_KOLKATA', ''),
        'stock_key' => 'kolkata',
        'pincode' => (string) (env('ORIGIN_PINCODE_KOLKATA') ?: '700001'),
        'pincode_placeholder' => ! env('ORIGIN_PINCODE_KOLKATA'),
        'delhivery_pickup' => (string) env('DELHIVERY_PICKUP_KOLKATA', ''),
    ],
    'DELHI' => [
        'name' => 'Delhi',
        'short' => 'DEL',
        'state' => 'Delhi',
        'b2b_warehouse_id' => (int) (env('B2B_WAREHOUSE_ID_DELHI') ?: 2),
        'zoho_location_id' => (string) env('ZOHO_LOCATION_ID_DELHI', ''),
        'stock_key' => 'delhi',
        'pincode' => (string) (env('ORIGIN_PINCODE_DELHI') ?: '110001'),
        'pincode_placeholder' => ! env('ORIGIN_PINCODE_DELHI'),
        'delhivery_pickup' => (string) env('DELHIVERY_PICKUP_DELHI', ''),
    ],
    'MUMBAI' => [
        'name' => 'Mumbai',
        'short' => 'MUM',
        'state' => 'Maharashtra',
        'b2b_warehouse_id' => (int) (env('B2B_WAREHOUSE_ID_MUMBAI') ?: 6),
        'zoho_location_id' => (string) env('ZOHO_LOCATION_ID_MUMBAI', ''),
        'stock_key' => 'mumbai',
        'pincode' => (string) (env('ORIGIN_PINCODE_MUMBAI') ?: '400001'),
        'pincode_placeholder' => ! env('ORIGIN_PINCODE_MUMBAI'),
        'delhivery_pickup' => (string) env('DELHIVERY_PICKUP_MUMBAI', ''),
    ],
];
