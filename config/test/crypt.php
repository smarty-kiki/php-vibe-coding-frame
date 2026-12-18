<?php

// 测试环境的字段加密 / 盲索引密钥。与开发环境使用不同密钥，仅用于测试服务器。
//
// AES-256-GCM 密钥为 32 字节随机值的 base64；盲索引 HMAC 密钥由同一 key_id 经 HKDF 派生。
// 轮换：在 keys 里新增 key id 并改 current_key_id，旧 key 保留；跑
// `php public/cli.php crypt:backfill --entity=实体名` 重写历史数据后再删除旧 key。
return [
    'current_key_id' => 'v1',
    'keys' => [
        'v1' => 'base64:3QrYLd55at0X/tCI5QQqRlsvJIseisCiMUIGxa3/4UY=',
    ],
];
