<?php

declare(strict_types=1);

$root = dirname(__DIR__);

return [
    'id' => 'cart-service',
    'basePath' => $root,
    'controllerNamespace' => 'app\\controllers',
    'timeZone' => 'Europe/Moscow',
    'components' => [
        'request' => [
            'cookieValidationKey' => 'cart-service-local-dev',
            'parsers' => [
                'application/json' => yii\web\JsonParser::class,
            ],
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
                'POST api/cart/calculate' => 'cart/calculate',
                'GET cart' => 'cart/index',
                '' => 'cart/index',
            ],
        ],
        'response' => [
            'format' => yii\web\Response::FORMAT_JSON,
        ],
        'log' => [
            'traceLevel' => 0,
            'targets' => [
                [
                    'class' => yii\log\FileTarget::class,
                    'levels' => ['error', 'warning'],
                    'logFile' => '@runtime/logs/app.log',
                ],
            ],
        ],
    ],
];
