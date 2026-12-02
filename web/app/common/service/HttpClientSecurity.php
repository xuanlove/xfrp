<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * HTTP 客户端安全选项助手
 *
 * 统一出站 HTTPS 请求的 TLS 证书校验策略：
 *   - 默认开启证书与主机名校验（VERIFYPEER/VERIFYHOST = true）
 *   - 管理员可在系统设置 tls_insecure_allow=1 显式豁免（自签名证书过渡场景）
 *   - 可选 tls_ca_bundle 指定自定义 CA 证书包
 *
 * 设置项（SettingService）：
 *   - tls_insecure_allow: '0'/'1'，默认 '0'
 *   - tls_ca_bundle: CA 证书包路径，空 = 使用系统默认
 */
class HttpClientSecurity
{
    /**
     * 返回 TLS 校验相关 cURL 选项
     *
     * @param bool $insecure 是否跳过校验（仅当调用方有明确豁免理由时传 true，默认遵循全局设置）
     * @return array CURLOPT_SSL_* 选项数组，供 curl_setopt_array 合并
     */
    public static function tlsOptions(bool $insecure = false): array
    {
        if (!$insecure) {
            $insecure = (new SettingService())->getBool('tls_insecure_allow');
        }

        $options = [
            CURLOPT_SSL_VERIFYPEER => !$insecure,
            CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
        ];

        $caBundle = (new SettingService())->get('tls_ca_bundle');
        if (!$insecure && $caBundle !== '' && is_file($caBundle)) {
            $options[CURLOPT_CAINFO] = $caBundle;
        }

        return $options;
    }
}
