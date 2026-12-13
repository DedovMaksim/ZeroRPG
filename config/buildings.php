<?php

return [
    'warehouse' => [
        'name' => 'Восстановить складской комплекс',
        'description' => 'Старый склад базы требует восстановления.',
        'cost' => [
            'scrap_metal' => 100,
            'copper' => 50,
            'electronics' => 10,
        ],
        'building' => [
            'name' => 'Склад',
            'level' => 1,
            'status' => 'active',
            'capacity' => 40,
        ],
    ],
    'repair_bay' => [
        'name' => 'Ремонтный отсек',
        'description' => 'Восстановить ремонтный отсек базы. После строительства робот сможет восстанавливать прочность за металлолом.',
        'requires' => ['warehouse'],
        'cost' => [
            'scrap_metal' => 15,
            'copper' => 5,
            'electronics' => 2,
        ],
        'building' => [
            'name' => 'Ремонтный отсек',
            'level' => 1,
            'status' => 'active',
            'capacity' => 0,
        ],
    ],
];
