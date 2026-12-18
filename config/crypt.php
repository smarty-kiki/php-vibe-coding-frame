<?php

// 字段加密与盲索引密钥配置。
//
// 开发 / 测试环境在 config/{env}/crypt.php 提供本地密钥；生产环境必须在 config/production/crypt.php
// 配置独立密钥（不入库）。这里保持空密钥：没配真实密钥时调用加密能力直接抛 CRYPT_KEY_MISSING，
// 不会静默使用仓库里的默认密钥。
//
// current_key_id：当前写入使用的 key id；keys：key id => 32 字节密钥（base64，可带 base64: 前缀）。
// 轮换时新增 key id 并改 current_key_id，旧 key 保留在 keys 里，回填完成后再删除旧 key。
return [
    'current_key_id' => '',
    'keys' => [],
];
