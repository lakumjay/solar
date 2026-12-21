<?php

return [
    // RTU Portal (Digital Reach) - credentials ONLY from server .env, never frontend.
    'portal_url' => env('RTU_PORTAL_URL', 'http://rtu.digireach.com:82'),
    'companies' => [
        [
            'key' => 'kashtbhanjan',
            'name' => 'Kashtbhanjan Green Energy',
            'username' => env('RTU_KASHTBHANJAN_USERNAME'),
            'password' => env('RTU_KASHTBHANJAN_PASSWORD'),
            'plant_id' => env('RTU_KASHTBHANJAN_PLANT_ID', '437'),
            'manufacture_id' => env('RTU_KASHTBHANJAN_MANUFACTURE_ID', '1'),
        ],
        [
            'key' => 'rajeshwari',
            'name' => 'Rajeshwari Solar',
            'username' => env('RTU_RAJESHWARI_USERNAME'),
            'password' => env('RTU_RAJESHWARI_PASSWORD'),
            'plant_id' => env('RTU_RAJESHWARI_PLANT_ID'),
            'manufacture_id' => env('RTU_RAJESHWARI_MANUFACTURE_ID', '1'),
        ],
        [
            'key' => 'sunrise',
            'name' => 'Sunrise Green Energy',
            'username' => env('RTU_SUNRISE_USERNAME'),
            'password' => env('RTU_SUNRISE_PASSWORD'),
            'plant_id' => env('RTU_SUNRISE_PLANT_ID'),
            'manufacture_id' => env('RTU_SUNRISE_MANUFACTURE_ID', '1'),
        ],
        [
            'key' => 'nilkanth',
            'name' => 'Nilkanth Green Energy',
            'username' => env('RTU_NILKANTH_USERNAME'),
            'password' => env('RTU_NILKANTH_PASSWORD'),
            'plant_id' => env('RTU_NILKANTH_PLANT_ID'),
            'manufacture_id' => env('RTU_NILKANTH_MANUFACTURE_ID', '1'),
        ],
    ],
];
