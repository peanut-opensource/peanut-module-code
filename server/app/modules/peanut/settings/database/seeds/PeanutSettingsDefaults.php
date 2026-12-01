<?php

declare(strict_types=1);

use PeanutAdmin\Modules\Settings\Infrastructure\BrandDefaults;
use think\migration\Seeder;

/** First activation provides neutral settings for the application-created default tenant. */
final class PeanutSettingsDefaults extends Seeder
{
    public function run(): void
    {
        $defaults = [
            'website' => BrandDefaults::website(),
            'copyright' => ['config' => []],
            'agreement' => ['service_title' => '', 'service_content' => '', 'privacy_title' => '', 'privacy_content' => ''],
            'site-statistics' => ['clarity_code' => ''],
            'member-profile' => ['user_avatar' => BrandDefaults::defaultImages()['user_avatar']],
            'login' => [
                'login_way' => [1, 2],
                'coerce_mobile' => 0,
                'login_agreement' => 0,
                'third_auth' => 0,
                'wechat_auth' => 0,
            ],
            'web-page' => ['status' => 1, 'page_status' => 0, 'page_url' => ''],
            'hot-search' => ['status' => 0],
        ];
        foreach ($defaults as $namespace => $value) {
            $this->execute(<<<'SQL'
INSERT INTO pa_tenant_setting (tenant_id, namespace, config_json, revision, create_time, update_time)
SELECT t.id, ?, ?, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM pa_tenant t
WHERE t.code = 'default' AND t.status = 'active'
  AND NOT EXISTS (
      SELECT 1 FROM pa_tenant_setting WHERE tenant_id = t.id AND namespace = ?
  )
SQL, [$namespace, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $namespace]);
        }
    }
}
