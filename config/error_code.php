<?php

return [
    'USER_NOT_FOUND' => 'user not found',
    'INVALID_PARAM' => 'invalid parameter: {param}',
    'PERMISSION_DENIED' => 'permission denied',
    'DB_ERROR' => 'database operation failed',

    // 加密字段
    'CRYPT_KEY_MISSING' => '加密密钥未配置',
    'CRYPT_KEY_INVALID' => '加密密钥不合法',
    'CRYPT_ENCRYPT_FAILED' => '加密失败',
    'CRYPT_DECRYPT_FAILED' => '解密失败',
    'CRYPT_QUERY_UNSUPPORTED' => '字段 {field} 已加密，不能直接用于查询条件',
    'CRYPT_BLIND_INDEX_MISSING' => '字段 {field} 未声明盲索引',
    'CRYPT_LAST4_MISSING' => '字段 {field} 未声明末四位派生列',
    'CRYPT_FIELD_NOT_ENCRYPTED' => '字段 {field} 未声明为加密字段',
    'CRYPT_QUERY_VALUE_INVALID' => '加密字段查询值不合法',
];
