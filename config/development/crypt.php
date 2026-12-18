<?php

// 开发环境的字段加密 / 盲索引密钥。仅用于本地开发，禁止用于生产。
//
// AES-256-GCM 密钥为 32 字节随机值的 base64；盲索引 HMAC 密钥由同一 key_id 经 HKDF 派生。
// 轮换：在 keys 里新增 key id 并改 current_key_id，旧 key 保留；跑
// `php public/cli.php crypt:backfill --entity=实体名` 重写历史数据后再删除旧 key。
return [
    'current_key_id' => 'v1',
    'keys' => [
        'v1' => 'base64:mVt3a9i4jDCh5k6uU4YIq+K8UYwV500RfvEJanB2dT8=',
    ],
];
