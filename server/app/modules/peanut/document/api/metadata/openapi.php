<?php

declare(strict_types=1);

$id = ['type' => 'integer','minimum' => 1];
$seq = ['type' => 'integer','minimum' => 0];
$text = ['type' => 'string'];
$key = ['type' => 'string','pattern' => '^file_[0-9a-f]{32}$'];
$digest = ['type' => 'string','pattern' => '^[0-9a-f]{64}$'];
$request = ['type' => 'string','pattern' => '^[A-Za-z0-9:_-]{1,128}$'];
$ref = static fn(string $name) => ['$ref' => '#/components/schemas/' . $name];
$object = static fn(array $properties, array $required) => ['type' => 'object','additionalProperties' => false,'properties' => $properties,'required' => $required];
$envelope = static fn(array $data) => $object(['code' => ['type' => 'integer','enum' => [20000]],'msg' => ['type' => 'string'],'data' => $data], ['code','msg','data']);
$structured = $object(['schemaVersion' => ['type' => 'string','enum' => ['peanut.richtext/1']],'editorModel' => ['type' => 'string','enum' => ['tiptap-prosemirror']],
    'content' => ['type' => 'object','additionalProperties' => true],'annotations' => ['type' => 'array','maxItems' => 0]], ['schemaVersion','editorModel','content','annotations']);
$metadata = $object(['document_id' => $id,'content_kind' => ['type' => 'string','enum' => ['rich_text','file_resource']],'schema_version' => $text,
    'status' => ['type' => 'string','enum' => ['active','archiving','archived','blocked_recovery']],'state_seq' => $seq,'auth_revision' => $id,
    'created' => ['type' => 'boolean']], ['document_id','content_kind','schema_version','status','state_seq','auth_revision']);
$reference = $object(['file_key' => $key,'variant_key' => ['type' => 'string','nullable' => true]], ['file_key','variant_key']);
$detail = $metadata;
$detail['properties'] += ['tenant_id' => $id,'owner' => $object(['module_key' => $text,'object_type' => $text,'object_id' => $text,'slot' => $text], ['module_key','object_type','object_id','slot']),
    'authorization_revision' => $digest,'structured_content' => ['allOf' => [$ref('DocumentStructuredContent')],'nullable' => true],
    'file_key' => ['type' => 'string','nullable' => true],'file_sha256' => ['type' => 'string','nullable' => true],'verified_mime_type' => ['type' => 'string','nullable' => true],
    'digest' => $digest,'persisted_at' => $text,'revision_id' => $id,'revision_no' => $id,'source_state_seq' => $seq,'confirmed' => ['type' => 'boolean','enum' => [true]],
    'references' => ['type' => 'array','items' => $reference],'file_keys' => ['type' => 'array','items' => $key]];
$version = $object(['document_id' => $id,'revision_id' => $id,'revision_no' => $id,'source_state_seq' => $seq,'digest' => $digest], ['document_id','revision_id','revision_no','source_state_seq','digest']);
$versionSummary = $object(['revision_id' => $id,'revision_no' => $id,'created_at' => $text,'source_state_seq' => $seq,
    'content_kind' => ['type' => 'string','enum' => ['rich_text','file_resource']]], ['revision_id','revision_no','created_at','source_state_seq','content_kind']);
$versionPage = $object(['document_id' => $id,'owner' => $detail['properties']['owner'],
    'items' => ['type' => 'array','maxItems' => 100,'items' => $versionSummary],
    'next_before_revision_no' => $id + ['nullable' => true]], ['document_id','owner','items','next_before_revision_no']);
$businessFields = ['operation_id' => $request,'phase' => ['type' => 'string','enum' => ['completed']],
    'lease_epoch' => $id,'binary_sha256' => $digest,'store_id' => $request + ['nullable' => true],'target_progress' => $seq];
$metadata['properties'] += $businessFields;
$version['properties'] += $metadata['properties'];
$businessOperation = $object(
    ['document_id' => $id,'operation_id' => $request,'action' => ['type' => 'string','enum' => ['version.create','version.restore','archive','restore','suggestion.accept']],
        'input_sha256' => $digest,'phase' => ['type' => 'string','enum' => ['prepared','attention','completed']],
        'target_progress' => $seq + ['nullable' => true],'store_id' => $request + ['nullable' => true],
        'state_seq' => $seq + ['nullable' => true],'binary_sha256' => $digest + ['nullable' => true],
        'released' => ['type' => 'boolean'],'result' => ['type' => 'object','additionalProperties' => false,'nullable' => true,
            'properties' => $version['properties'] + ['cancelled' => ['type' => 'boolean'], 'conflict_code' => $text],
            'required' => ['document_id','state_seq','auth_revision','status','operation_id','phase','lease_epoch','binary_sha256','store_id','target_progress']]],
    ['document_id','operation_id','action','input_sha256','phase','target_progress','store_id','state_seq','binary_sha256','released','result'],
);
$businessResult = $businessOperation['properties']['result'];
unset($businessResult['nullable']);
$save = $object(['document_id' => $id,'state_seq' => $seq,'persisted_at' => $text,'digest' => $digest,'file_key' => $key], ['document_id','state_seq','digest']);
$capability = $object(['contentKind' => ['type' => 'string','enum' => ['rich_text','file_resource']],'verifiedMimeType' => ['type' => 'string','nullable' => true],
    'viewerAdapterId' => ['type' => 'string','nullable' => true],'editorAdapterId' => ['type' => 'string','nullable' => true],'canView' => ['type' => 'boolean'],
    'canEdit' => ['type' => 'boolean'],'canDownloadOriginal' => ['type' => 'boolean'],'state' => ['type' => 'string','enum' => ['permission_denied','preview_unavailable','edit_unsupported','service_unavailable','read_only','available']],
    'unavailableReason' => ['type' => 'string','nullable' => true],'capabilityRevision' => $digest], ['contentKind','verifiedMimeType','viewerAdapterId','editorAdapterId','canView','canEdit','canDownloadOriginal','state','unavailableReason','capabilityRevision']);
$capabilities = $object(['document_id' => $id,'can_view' => ['type' => 'boolean'],'can_edit' => ['type' => 'boolean'],'can_download_original' => ['type' => 'boolean'],
    'collaboration_enabled' => ['type' => 'boolean'],'capabilities' => $capability], ['document_id','can_view','can_edit','can_download_original','collaboration_enabled','capabilities']);
$operation = static function (string $name, string $response, ?array $input = null, array $parameters = []) use ($ref): array {
    $operation = ['tags' => ['Document'],'operationId' => $name,'parameters' => $parameters,'responses' => [
        '200' => ['description' => 'Current owner-authorized document result. Confirmed versions are immutable and committed, not business approval.',
            'content' => ['application/json' => ['schema' => $ref($response)]]]]];
    foreach ([401,403,404,409,422] as $status) {
        $operation['responses'][(string) $status] = ['$ref' => '#/components/responses/ErrorResponse'];
    }
    if ($input !== null) {
        $operation['requestBody'] = ['required' => true,'content' => ['application/json' => ['schema' => $input]]];
    }
    return $operation;
};
$parameters = [['name' => 'document_id','in' => 'query','required' => true,'schema' => $id],['name' => 'revision_id','in' => 'query','schema' => $id]];
$base = ['document_id' => $id,'expected_state_seq' => $seq,'request_id' => $request];

$commentSource = $object([
    'document_id' => $id, 'revision_id' => $id, 'revision_no' => $id, 'source_state_seq' => $seq,
    'version_digest' => $digest, 'text_profile' => ['type' => 'string', 'enum' => ['peanut.richtext.plain-text/1']],
    'offset_unit' => ['type' => 'string', 'enum' => ['unicode-code-point']],
    'text' => $text, 'text_sha256' => $digest, 'text_length' => $seq, 'owner' => $detail['properties']['owner'],
], ['document_id','revision_id','revision_no','source_state_seq','version_digest','text_profile','offset_unit','text','text_sha256','text_length','owner']);
$commentBinding = ['version_digest' => $digest, 'text_profile' => $commentSource['properties']['text_profile'], 'text_sha256' => $digest];
$commentAnchor = ['start_offset' => $seq, 'end_offset' => $id, 'quote' => ['type' => 'string','minLength' => 1,'maxLength' => 4096]];
$suggestionAnchor = array_replace($commentAnchor, ['end_offset' => $seq, 'quote' => ['type' => 'string','minLength' => 0,'maxLength' => 4096]]);
$commentState = ['type' => 'string','enum' => ['open','resolved']];
$commentAction = ['type' => 'string','enum' => ['create','reply','resolve','reopen','suggest','accept','reject']];
$suggestionFields = ['candidate_content' => $ref('DocumentStructuredContent'), 'candidate_sha256' => $digest,
    'decision' => ['type' => 'string','enum' => ['pending','accepted','rejected']],
    'decided_by_member_id' => $id + ['nullable' => true], 'decided_at' => $text + ['nullable' => true],
    'result_revision_id' => $id + ['nullable' => true], 'result_state_seq' => $seq + ['nullable' => true]];
$suggestion = $object($suggestionFields, array_keys($suggestionFields)) + ['nullable' => true];
$commentThreadFields = ['thread_id' => $id,'document_id' => $id,'revision_id' => $id] + $commentBinding + $commentAnchor + [
    'status' => $commentState,'thread_revision' => $id,'created_by_member_id' => $id,'updated_by_member_id' => $id,
    'created_at' => $text,'updated_at' => $text,
    'suggestion' => $suggestion,
];
$commentThread = $object(array_replace($commentThreadFields, $suggestionAnchor), array_keys($commentThreadFields));
$commentMessageFields = ['message_id' => $id,'thread_id' => $id,'thread_revision' => $id,'action' => $commentAction,
    'body' => ['type' => 'string','nullable' => true,'minLength' => 1,'maxLength' => 4000],
    'actor_member_id' => $id,'created_at' => $text];
$commentMessage = $object($commentMessageFields, array_keys($commentMessageFields));
$commentReceiptFields = ['document_id' => $id,'revision_id' => $id] + $commentBinding + [
    'request_id' => $request,'action' => $commentAction,'thread_id' => $id,'thread_revision' => $id,
    'status' => $commentState,'message_id' => $id,'actor_member_id' => $id,'created_at' => $text,
    'suggestion' => $suggestion,
];
$commentInputs = ['document_id' => $id,'revision_id' => $id,'request_id' => $request] + $commentBinding;
$commentExisting = ['thread_id' => $id,'expected_thread_revision' => $id];
$commentBody = ['body' => ['type' => 'string','minLength' => 1,'maxLength' => 4000]];
$commentOperation = static function (string $name, string $response, ?array $input = null, array $parameters = []) use ($operation): array {
    $value = $operation($name, $response, $input, $parameters);
    $value['responses']['400'] = ['$ref' => '#/components/responses/ErrorResponse'];
    $value['responses']['200']['description'] = 'Current owner-authorized immutable revision comments. Unicode code point offsets are half-open [start,end); no automatic reanchoring. Every write and replay requires current owner edit.';
    return $value;
};
$commentParameters = [['name' => 'document_id','in' => 'query','required' => true,'schema' => $id],
    ['name' => 'revision_id','in' => 'query','required' => true,'schema' => $id]];
$commentPaths = [
    '/adminapi/v1/document/document-revision-comment/threads' => ['get' => $commentOperation(
        'documentRevisionCommentThreads',
        'DocumentCommentThreadsResponse',
        null,
        [...$commentParameters, ['name' => 'limit','in' => 'query','schema' => $id + ['maximum' => 100,'default' => 20]],
            ['name' => 'before_thread_id','in' => 'query','schema' => $id]],
    )],
    '/adminapi/v1/document/document-revision-comment/thread' => ['get' => $commentOperation(
        'documentRevisionCommentThread',
        'DocumentCommentThreadResponse',
        null,
        [...$commentParameters, ['name' => 'thread_id','in' => 'query','required' => true,'schema' => $id],
            ['name' => 'limit','in' => 'query','schema' => $id + ['maximum' => 100,'default' => 50]],
            ['name' => 'after_message_id','in' => 'query','schema' => $id]],
    )],
];
foreach (['create' => 'create-thread', 'reply' => 'reply', 'resolve' => 'resolve', 'reopen' => 'reopen'] as $action => $route) {
    $input = $commentInputs + ($action === 'create' ? $commentAnchor : $commentExisting)
        + (in_array($action, ['create','reply'], true) ? $commentBody : []);
    $commentPaths['/adminapi/v1/document/document-revision-comment/' . $route] = ['post' => $commentOperation(
        'documentRevisionComment' . ucfirst($action),
        'DocumentCommentReceiptResponse',
        $object($input, array_keys($input)),
    )];
}
foreach (['create','accept','reject'] as $action) {
    $input = $commentInputs + ($action === 'create' ? $suggestionAnchor + $commentBody + ['candidate_content' => $ref('DocumentStructuredContent')] : $commentExisting)
        + ($action === 'accept' ? ['expected_state_seq' => $seq] : []);
    $commentPaths['/adminapi/v1/document/document-revision-suggestion/' . $action . '-suggestion'] = ['post' => $commentOperation(
        'documentRevisionSuggestion' . ucfirst($action), 'DocumentSuggestionReceiptResponse', $object($input, array_keys($input)))];
}
$changeFields = ['change_id' => $id, 'document_id' => $id, 'state_seq' => $seq, 'kind' => ['type' => 'string','enum' => ['solo.save','version.restore','suggestion.accept','collaboration.update']],
    'actor_member_id' => $id + ['nullable' => true], 'source_label' => $text, 'from_projection_sha256' => $digest, 'to_projection_sha256' => $digest,
    'before_text' => $text, 'after_text' => $text, 'created_at' => $text, 'operation_id' => $request];
$commentPaths['/adminapi/v1/document/document/changes'] = ['get' => $operation('documentChanges', 'DocumentChangesResponse', null,
    [['name' => 'document_id','in' => 'query','required' => true,'schema' => $id], ['name' => 'limit','in' => 'query','schema' => $id + ['maximum' => 100]],
        ['name' => 'before_change_id','in' => 'query','schema' => $id]])];
$commentSchemas = [
    'DocumentSuggestion' => $suggestion,
    'DocumentSuggestionReceiptResponse' => $envelope($object($commentReceiptFields + ['result_revision_id' => $id,'result_state_seq' => $seq], array_keys($commentReceiptFields))),
    'DocumentChangesResponse' => $envelope($object(['items' => ['type' => 'array','maxItems' => 100,'items' => $object($changeFields, array_keys($changeFields))],
        'next_before_change_id' => $id + ['nullable' => true]], ['items','next_before_change_id'])),
    'DocumentCommentSource' => $commentSource,
    'DocumentCommentThread' => $commentThread,
    'DocumentCommentMessage' => $commentMessage,
    'DocumentCommentThreadsResponse' => $envelope($object([
        'source' => $commentSource,'can_write' => ['type' => 'boolean'],
        'items' => ['type' => 'array','maxItems' => 100,'items' => $commentThread],
        'next_before_thread_id' => $id + ['nullable' => true],
    ], ['source','can_write','items','next_before_thread_id'])),
    'DocumentCommentThreadResponse' => $envelope($object([
        'source' => $commentSource,'can_write' => ['type' => 'boolean'],'thread' => $commentThread,
        'messages' => ['type' => 'array','maxItems' => 100,'items' => $commentMessage],
        'next_after_message_id' => $id + ['nullable' => true],
    ], ['source','can_write','thread','messages','next_after_message_id'])),
    'DocumentCommentReceiptResponse' => $envelope($object($commentReceiptFields, array_keys($commentReceiptFields))),
];

return ['paths' => [
    '/adminapi/v1/document/document/target' => ['get' => $operation(
        'getDocumentTarget',
        'DocumentTargetResponse',
        null,
        [['name' => 'document_id','in' => 'query','required' => true,'schema' => $id],['name' => 'request_id','in' => 'query','required' => true,'schema' => $request]],
    )],
    '/adminapi/v1/document/document/cancel-target' => ['post' => $operation(
        'cancelDocumentTarget',
        'DocumentTargetCancelResponse',
        $object(['document_id' => $id,'request_id' => $request], ['document_id','request_id']),
    )],
    '/adminapi/v1/document/document/operation' => ['get' => $operation(
        'queryDocumentBusinessOperation',
        'DocumentBusinessOperationResponse',
        null,
        [['name' => 'document_id','in' => 'query','required' => true,'schema' => $id],['name' => 'operation_id','in' => 'query','required' => true,'schema' => $request]],
    )],
    '/adminapi/v1/document/document/detail' => ['get' => $operation('documentDetail', 'DocumentDetailResponse', null, $parameters)],
    '/adminapi/v1/document/document/versions' => ['get' => $operation(
        'documentVersions',
        'DocumentVersionsResponse',
        null,
        [['name' => 'document_id','in' => 'query','required' => true,'schema' => $id],
            ['name' => 'limit','in' => 'query','schema' => $id + ['maximum' => 100,'default' => 20]],
            ['name' => 'before_revision_no','in' => 'query','schema' => $id]],
    )],
    '/adminapi/v1/document/document/capabilities' => ['get' => $operation('documentCapabilities', 'DocumentCapabilitiesResponse', null, [...$parameters,['name' => 'intent','in' => 'query','required' => true,'schema' => ['type' => 'string','enum' => ['view','edit']]]])],
    '/adminapi/v1/document/document/solo-save' => ['post' => $operation('saveSoloDocument', 'DocumentSaveResponse', $object($base + ['structured_content' => $ref('DocumentStructuredContent')], ['document_id','expected_state_seq','request_id','structured_content']))],
    '/adminapi/v1/document/document/bind-resource' => ['post' => $operation('bindDocumentResource', 'DocumentSaveResponse', $object($base + ['file_key' => $key], ['document_id','expected_state_seq','request_id','file_key']))],
    '/adminapi/v1/document/document/create-version' => ['post' => $operation('createDocumentVersion', 'DocumentVersionResponse', $object(['document_id' => $id,'expected_state_seq' => $seq,'reason' => ['type' => 'string','minLength' => 1,'maxLength' => 255],'idempotency_key' => $request], ['document_id','expected_state_seq','reason','idempotency_key']))],
    '/adminapi/v1/document/document/restore-version' => ['post' => $operation('restoreDocumentVersion', 'DocumentVersionResponse', $object($base + ['revision_id' => $id], ['document_id','expected_state_seq','request_id','revision_id']))],
    '/adminapi/v1/document/document/archive' => ['post' => $operation('archiveDocument', 'DocumentMetadataResponse', $object(['document_id' => $id,'expected_auth_revision' => $id,'request_id' => $request], ['document_id','expected_auth_revision','request_id']))],
    '/adminapi/v1/document/document/restore' => ['post' => $operation('restoreDocument', 'DocumentMetadataResponse', $object(['document_id' => $id,'expected_auth_revision' => $id,'request_id' => $request], ['document_id','expected_auth_revision','request_id']))],
] + $commentPaths, 'components' => ['schemas' => [
    'DocumentStructuredContent' => $structured,'DocumentMetadataResponse' => $envelope($metadata),'DocumentDetailResponse' => $envelope($detail),
    'DocumentVersionResponse' => $envelope($version),'DocumentSaveResponse' => $envelope($save),'DocumentCapabilitiesResponse' => $envelope($capabilities),
    'DocumentVersionsResponse' => $envelope($versionPage),
    'DocumentBusinessOperationResponse' => $envelope($businessOperation),
    'DocumentTargetResponse' => $envelope($object(
        ['document_id' => $id,'request_id' => $request,
            'phase' => ['type' => 'string','enum' => ['not_prepared','prepared','confirmed','consumed','canceled']],
            'target_binary_sha256' => $digest + ['nullable' => true],'target_projection_sha256' => $digest + ['nullable' => true],'target_progress' => $seq + ['nullable' => true],
            'store_id' => $request + ['nullable' => true],'state_seq' => $seq + ['nullable' => true],
            'committed_binary_sha256' => $digest + ['nullable' => true],'revision_id' => $id + ['nullable' => true]],
        ['document_id','request_id','phase','target_binary_sha256','target_projection_sha256','target_progress','store_id','state_seq','committed_binary_sha256','revision_id'],
    )),
    'DocumentTargetCancelResponse' => $envelope($object(['document_id' => $id,'request_id' => $request,
        'phase' => ['type' => 'string','enum' => ['canceled']]], ['document_id','request_id','phase'])),
    'DocumentBusinessResult' => $businessResult,
    'DocumentContentCapabilities' => $capability,
] + $commentSchemas]];
