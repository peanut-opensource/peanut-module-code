<?php

declare(strict_types=1);

namespace PeanutAdmin\Modules\Article\Controller;

use app\adminapi\controller\BaseAdminController;
use PeanutAdmin\Modules\Article\Contract\ArticleAdministration;
use think\response\Json;
use think\App;

final class DocumentController extends BaseAdminController
{
    public function __construct(
        App $app,
        private readonly ArticleAdministration $crud,
    ) {
        parent::__construct($app);
    }

    public function htmlPreview(): Json
    {
        $input = $this->bodyInput($this->request->get(), false);
        return $this->data($this->crud->bodyHtmlPreview($this->tenantAdminContext(), $input['id']));
    }

    public function htmlMigrate(): Json
    {
        return $this->data($this->crud->bodyHtmlMigrate($this->tenantAdminContext(), $this->request->post()));
    }
    public function editor(): Json
    {
        $input = $this->bodyInput($this->request->get(), false);
        return $this->data($this->crud->bodyEditor($this->tenantAdminContext(), $input['id']));
    }

    public function transport(): Json
    {
        $input = $this->bodyInput($this->request->post(), false);
        return $this->data($this->crud->bodyTransport($this->tenantAdminContext(), $input['id']));
    }

    public function save(): Json
    {
        return $this->data($this->crud->bodySave($this->tenantAdminContext(), $this->request->post()));
    }

    public function saveOperation(): Json
    {
        $input = $this->bodyInput($this->request->get(), true);
        return $this->data($this->crud->bodySaveOperation($this->tenantAdminContext(), $input['id'], $input['request_id']));
    }

    private function bodyInput(array $input, bool $requestId): array
    {
        if (array_diff(array_keys($input), $requestId ? ['id', 'request_id'] : ['id']) !== []
            || $requestId && (!is_string($input['request_id'] ?? null)
                || preg_match('/^[A-Za-z0-9:_-]{1,128}$/D', $input['request_id']) !== 1)) {
            throw \app\common\exception\BusinessException::invalid('ARTICLE_DOCUMENT_INPUT_INVALID', '资讯正文输入无效');
        }
        $raw = $input['id'] ?? null;
        if (!is_int($raw) && !(is_string($raw) && preg_match('/^[1-9][0-9]*$/D', $raw) === 1)) {
            throw \app\common\exception\BusinessException::invalid('ARTICLE_DOCUMENT_INPUT_INVALID', '资讯 ID 无效');
        }
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9007199254740991]]);
        if ($id === false) {
            throw \app\common\exception\BusinessException::invalid('ARTICLE_DOCUMENT_INPUT_INVALID', '资讯 ID 无效');
        }
        return ['id' => $id] + ($requestId ? ['request_id' => $input['request_id']] : []);
    }

    public function ensure(): Json
    {
        $input = $this->request->post();
        if (array_diff(array_keys($input), ['id','request_id']) !== [] || !is_string($input['request_id'] ?? null)) {
            throw \app\common\exception\BusinessException::invalid('ARTICLE_DOCUMENT_INPUT_INVALID', '资讯文档输入无效');
        }
        $raw = $input['id'] ?? null;
        if (!is_int($raw) && !(is_string($raw) && preg_match('/^[1-9][0-9]*$/D', $raw) === 1)) {
            throw \app\common\exception\BusinessException::invalid('ARTICLE_DOCUMENT_INPUT_INVALID', '资讯 ID 无效');
        }
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw \app\common\exception\BusinessException::invalid('ARTICLE_DOCUMENT_INPUT_INVALID', '资讯 ID 无效');
        }
        return $this->data($this->crud->bodyDocument($this->tenantAdminContext(), $id, $input['request_id']));
    }
}
