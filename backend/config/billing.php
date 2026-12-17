<?php

return [
    /*
     * SRS decision 5 (owner, 17 Dec 2026): extra SMS are sold in packs at one price for every
     * business. The Super Admin records an SMS add-on in whole packs only, at this price.
     */
    'sms_pack' => [
        'size' => (int) env('SMS_PACK_SIZE', 100),
        'price' => (int) env('SMS_PACK_PRICE', 10000),
    ],
];
