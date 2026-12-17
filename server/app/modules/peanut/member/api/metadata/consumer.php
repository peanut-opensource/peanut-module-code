<?php

declare(strict_types=1);

$common = require dirname(__DIR__, 5) . '/api/metadata/application/common.php';
$ref = $common['ref'];
$responseRef = $common['responseRef'];
$emptySuccess = $common['emptySuccess'];
$operation = $common['operation'];
$applicationError = $responseRef('ErrorResponse');
$legacyPaths = json_decode(<<<'JSON'
{
    "/api/v1/member/member-verification/send-code": {
        "x-peanut-required-modules": [
            "peanut.member",
            "peanut.notification"
        ],
        "post": {
            "tags": [
                "Notice"
            ],
            "operationId": "sendVerificationCode",
            "requestBody": {
                "required": true,
                "content": {
                    "application/json": {
                        "schema": {
                            "type": "object",
                            "required": [
                                "scene"
                            ],
                            "properties": {
                                "scene": {
                                    "type": "string"
                                },
                                "mobile": {
                                    "type": "string"
                                }
                            }
                        }
                    }
                }
            },
            "responses": {
                "200": {
                    "description": "验证码发送请求已受理"
                },
                "400": {
                    "$ref": "#/components/responses/ErrorResponse"
                },
                "403": {
                    "$ref": "#/components/responses/ErrorResponse"
                },
                "409": {
                    "$ref": "#/components/responses/ErrorResponse"
                }
            },
            "x-peanut-errors": [
                "VERIFICATION_CODE_SEND_REJECTED"
            ]
        }
    }
}
JSON, true, 512, JSON_THROW_ON_ERROR);
$legacyPaths['/api/v1/member/member-verification/send-code']['post']['responses']['200'] += $emptySuccess;

return [
    'paths' => [
        ...$legacyPaths,
        '/api/v1/member/member-login/logout' => ['x-peanut-required-modules' => ['peanut.member'], 'post' => $operation(
            'logoutMemberSession',
            'Auth',
            ['200' => $emptySuccess, '401' => $applicationError, '403' => $applicationError],
        )],
    ],
];
