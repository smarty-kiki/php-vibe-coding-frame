<?php

// 字段级加密存储：AES-256-GCM
//
// 内存里的实体始终是明文；只在 DAO 生成 SQL（dump_insert_sql / dump_update_sql）与
// 从数据库行还原实体（row_to_entity）时加解密，见 frame/orm_entity.php。
//
// 密文格式：enc:<key_id>:<base64(iv || tag || ciphertext)>
//   iv        12 字节随机值，每次加密都重新生成（GCM 下禁止重复 nonce）
//   tag       16 字节 GCM 认证标签，篡改或密钥/AAD 不对时解密失败
//   ciphertext 与明文等长
//
// 盲索引（blind index）：给加密字段生成 HMAC-SHA256 索引，支持等值查询。HMAC 密钥由同一
// key_id 的加密密钥经 HKDF-SHA256 派生（info=blind_index），与 AES 密钥分离，随 key_id 一起轮换。
// 索引绑定作用域 scope（table.field）：同一明文在不同列得到的 token 不同。
//
// 密钥配置在 config/{env}/crypt.php：
//   ['current_key_id' => 'v1', 'keys' => ['v1' => 'base64:<32 字节密钥>']]
// 轮换时在 keys 里新增 key id 并把 current_key_id 指到新值，旧 key 保留：
//   - 解密按密文里的 key id 取密钥
//   - 盲索引查询会用 keys 里所有 key id 生成候选 token（in 查询），轮换期新旧数据都能查到
//   - 跑 `php public/cli.php crypt:backfill --entity=xxx` 把历史数据重写为当前密钥后，才可删除旧 key

define('CRYPT_CIPHER', 'aes-256-gcm');
define('CRYPT_IV_LENGTH', 12);
define('CRYPT_TAG_LENGTH', 16);
define('CRYPT_ENVELOPE_PREFIX', 'enc:');
define('CRYPT_BLIND_INDEX_INFO', 'blind_index');
define('CRYPT_LAST4_LENGTH', 4);

function crypt_config(): array
{
    static $config = null;

    if (is_null($config)) {
        $config = config('crypt');
    }

    otherwise(
        is_array($config) && not_empty($config['current_key_id'] ?? null) && not_empty($config['keys'] ?? null),
        'crypt config missing current_key_id or keys',
        'exception',
        'CRYPT_KEY_MISSING');

    return $config;
}

function crypt_key(string $key_id): string
{
    static $keys = [];

    if (isset($keys[$key_id])) {
        return $keys[$key_id];
    }

    otherwise(
        preg_match('/^[A-Za-z0-9_-]+$/', $key_id) === 1,
        'crypt key id contains invalid characters: '.$key_id,
        'exception',
        'CRYPT_KEY_INVALID');

    $config = crypt_config();

    otherwise(
        isset($config['keys'][$key_id]),
        'crypt key not found: '.$key_id,
        'exception',
        'CRYPT_KEY_MISSING');

    $key = (string) $config['keys'][$key_id];

    if (str_starts_with($key, 'base64:')) {
        $key = substr($key, 7);
    }

    $decoded = base64_decode($key, true);

    otherwise(
        is_string($decoded) && strlen($decoded) === 32,
        'crypt key must be 32 bytes: '.$key_id,
        'exception',
        'CRYPT_KEY_INVALID');

    return $keys[$key_id] = $decoded;
}

function crypt_current_key_id(): string
{
    return (string) crypt_config()['current_key_id'];
}

// 盲索引 HMAC 密钥：从同一 key_id 的加密密钥通过 HKDF 派生，避免直接复用 AES 密钥
function crypt_blind_index_key(string $key_id): string
{
    static $keys = [];

    if (isset($keys[$key_id])) {
        return $keys[$key_id];
    }

    $derived = hash_hkdf('sha256', crypt_key($key_id), 32, CRYPT_BLIND_INDEX_INFO);

    otherwise(
        is_string($derived) && strlen($derived) === 32,
        'crypt blind index key derivation failed: '.$key_id,
        'exception',
        'CRYPT_KEY_INVALID');

    return $keys[$key_id] = $derived;
}

// $aad 建议传「表名.字段名」：把密文绑定到列上，换列拼接的密文无法通过认证
function crypt_encrypt($plaintext, string $aad = ''): string
{
    otherwise(
        is_scalar($plaintext),
        'crypt plaintext must be scalar',
        'exception',
        'CRYPT_ENCRYPT_FAILED');

    $key_id = crypt_current_key_id();
    $iv = random_bytes(CRYPT_IV_LENGTH);
    $tag = '';

    $ciphertext = openssl_encrypt(
        (string) $plaintext,
        CRYPT_CIPHER,
        crypt_key($key_id),
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        $aad,
        CRYPT_TAG_LENGTH
    );

    otherwise(
        is_string($ciphertext) && strlen($tag) === CRYPT_TAG_LENGTH,
        'crypt encrypt failed',
        'exception',
        'CRYPT_ENCRYPT_FAILED');

    return CRYPT_ENVELOPE_PREFIX.$key_id.':'.base64_encode($iv.$tag.$ciphertext);
}

function crypt_decrypt($stored, string $aad = ''): string
{
    otherwise(
        is_string($stored),
        'crypt ciphertext must be string',
        'exception',
        'CRYPT_DECRYPT_FAILED');

    otherwise(
        str_starts_with($stored, CRYPT_ENVELOPE_PREFIX),
        'crypt decrypt failed: invalid ciphertext format',
        'exception',
        'CRYPT_DECRYPT_FAILED');

    $rest = substr($stored, strlen(CRYPT_ENVELOPE_PREFIX));
    $separator = strpos($rest, ':');

    otherwise(
        $separator !== false && $separator > 0,
        'crypt decrypt failed: invalid ciphertext format',
        'exception',
        'CRYPT_DECRYPT_FAILED');

    $key_id = substr($rest, 0, $separator);
    $raw = base64_decode(substr($rest, $separator + 1), true);

    otherwise(
        is_string($raw) && strlen($raw) >= CRYPT_IV_LENGTH + CRYPT_TAG_LENGTH,
        'crypt decrypt failed: invalid ciphertext payload',
        'exception',
        'CRYPT_DECRYPT_FAILED');

    $iv = substr($raw, 0, CRYPT_IV_LENGTH);
    $tag = substr($raw, CRYPT_IV_LENGTH, CRYPT_TAG_LENGTH);
    $ciphertext = substr($raw, CRYPT_IV_LENGTH + CRYPT_TAG_LENGTH);

    $plaintext = openssl_decrypt(
        $ciphertext,
        CRYPT_CIPHER,
        crypt_key($key_id),
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        $aad
    );

    otherwise(
        is_string($plaintext),
        'crypt decrypt failed: authentication failed for '.$aad,
        'exception',
        'CRYPT_DECRYPT_FAILED');

    return $plaintext;
}

// 当前密钥生成的盲索引 token（写入 / 回填用）
function crypt_blind_index_token($value, string $scope, ?string $key_id = null): string
{
    otherwise(
        is_scalar($value),
        'crypt blind index value must be scalar',
        'exception',
        'CRYPT_QUERY_VALUE_INVALID');

    $key_id = $key_id ?? crypt_current_key_id();

    return hash_hmac('sha256', $scope."\0".(string) $value, crypt_blind_index_key($key_id));
}

// 查询用：用 keys 里所有 key id 生成候选 token（支持轮换期新旧数据并存）
function crypt_blind_index_tokens($value, string $scope): array
{
    $tokens = [];

    foreach (array_keys(crypt_config()['keys']) as $key_id) {
        $tokens[] = crypt_blind_index_token($value, $scope, (string) $key_id);
    }

    return array_values(array_unique($tokens));
}

// 末四位派生值：按 UTF-8 字符取末尾 4 个字符，不足 4 个返回原串
function crypt_last4($value): string
{
    $value = (string) $value;

    if ($value === '') {
        return '';
    }

    if (function_exists('mb_substr')) {
        return mb_substr($value, -CRYPT_LAST4_LENGTH, null, 'UTF-8');
    }

    if (preg_match('/.{1,'.CRYPT_LAST4_LENGTH.'}\z/us', $value, $match) === 1) {
        return $match[0];
    }

    return substr($value, -CRYPT_LAST4_LENGTH);
}

// 迁移时按密文长度估算列大小（base64 后的字符数，含 enc:<key_id>: 前缀）
function crypt_ciphertext_length(int $plaintext_bytes, ?string $key_id = null): int
{
    $key_id = $key_id ?? crypt_current_key_id();

    $raw_length = CRYPT_IV_LENGTH + CRYPT_TAG_LENGTH + $plaintext_bytes;
    $base64_length = 4 * (int) ceil($raw_length / 3);

    return strlen(CRYPT_ENVELOPE_PREFIX) + strlen($key_id) + 1 + $base64_length;
}
