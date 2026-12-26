<?php

return [
   'routes' => [
       // Page routes
       ['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],

       // Administrative read-only review
       ['name' => 'review_share#page', 'url' => '/api/review/members/{appRef}/shares', 'verb' => 'GET'],
       ['name' => 'review_group#page', 'url' => '/api/review/members/{appRef}/group-members', 'verb' => 'GET'],
       ['name' => 'review#index', 'url' => '/review', 'verb' => 'GET'],
       ['name' => 'review#groups', 'url' => '/api/review/groups', 'verb' => 'GET'],
       ['name' => 'folder_inventory#page', 'url' => '/api/review/folder-inventory', 'verb' => 'GET'],
       ['name' => 'folder_batch#create', 'url' => '/api/review/folder-batches', 'verb' => 'POST'],
       ['name' => 'folder_batch#listing', 'url' => '/api/review/folder-batches', 'verb' => 'GET'],
       ['name' => 'folder_batch#append', 'url' => '/api/review/folder-batches/{batchId}/revisions', 'verb' => 'POST'],
       ['name' => 'folder_batch#revision', 'url' => '/api/review/folder-batches/{batchId}/revisions/{revision}', 'verb' => 'GET'],
       ['name' => 'review#members', 'url' => '/api/review/groups/{hash}/members', 'verb' => 'GET'],

       ['name' => 'detail_artifact#getDetail', 'url' => '/api/review/members/{appRef}/evidence/{evidenceId}/details/{detailId}', 'verb' => 'GET'],
       ['name' => 'preview_artifact#getPreview', 'url' => '/api/review/members/{appRef}/evidence/{evidenceId}/preview', 'verb' => 'GET'],

       ['name' => 'review#missingFindings', 'url' => '/api/review/missing-findings', 'verb' => 'GET'],
        ['name' => 'review#reference', 'url' => '/api/review/references/{appRef}', 'verb' => 'GET'],
       ['name' => 'evidence_search#search', 'url' => '/api/review/evidence', 'verb' => 'GET'],
       ['name' => 'evidence#history', 'url' => '/api/review/members/{appRef}/evidence', 'verb' => 'GET'],
       ['name' => 'content_evidence#history', 'url' => '/api/review/members/{appRef}/content-evidence', 'verb' => 'GET'],

       ['name' => 'plan#create', 'url' => '/api/review/plans', 'verb' => 'POST'],
       ['name' => 'plan#listing', 'url' => '/api/review/plans', 'verb' => 'GET'],
       ['name' => 'plan#append', 'url' => '/api/review/plans/{planId}/revisions', 'verb' => 'POST'],
       ['name' => 'plan#revision', 'url' => '/api/review/plans/{planId}/revisions/{revision}', 'verb' => 'GET'],
       ['name' => 'plan#currentStatus', 'url' => '/api/review/plans/{planId}/revisions/{revision}/current-status', 'verb' => 'GET'],
       ['name' => 'plan#indexedRoutes', 'url' => '/api/review/plans/{planId}/revisions/{revision}/removals/{removeRef}/indexed-routes', 'verb' => 'GET'],
       ['name' => 'plan#export', 'url' => '/api/review/plans/{planId}/revisions/{revision}/export', 'verb' => 'GET'],
       ['name' => 'action_report#listing', 'url' => '/api/review/action-reports', 'verb' => 'GET'],
       ['name' => 'action_report#report', 'url' => '/api/review/action-reports/{reportId}', 'verb' => 'GET'],
       ['name' => 'action_report#approval', 'url' => '/api/review/action-reports/{reportId}/approvals/{actionRef}', 'verb' => 'GET'],
       ['name' => 'action_report#approve', 'url' => '/api/review/action-reports/{reportId}/approvals', 'verb' => 'POST'],
       ['name' => 'action_report#enqueue', 'url' => '/api/review/action-reports/{reportId}/execution-requests', 'verb' => 'POST'],

       ['name' => 'check_job#create', 'url' => '/api/review/checks', 'verb' => 'POST'],
       ['name' => 'check_job#listing', 'url' => '/api/review/checks', 'verb' => 'GET'],
       ['name' => 'check_job#get', 'url' => '/api/review/checks/{jobId}', 'verb' => 'GET'],
       ['name' => 'check_job#cancel', 'url' => '/api/review/checks/{jobId}/cancel', 'verb' => 'POST'],

       ['name' => 'worker_control#status', 'url' => '/api/review/worker', 'verb' => 'GET'],
       ['name' => 'worker_control#start', 'url' => '/api/review/worker/start', 'verb' => 'POST'],
       ['name' => 'worker_control#stop', 'url' => '/api/review/worker/stop', 'verb' => 'POST'],
       // Filter routes
       ['name' => 'filter#index', 'url' => '/api/filters', 'verb' => 'GET'],
       ['name' => 'filter#create', 'url' => '/api/filters', 'verb' => 'POST'],
       ['name' => 'filter#destroy', 'url' => '/api/filters/{id}', 'verb' => 'DELETE'],

       // Duplicate routes
       ['name' => 'duplicate_api#find', 'url' => '/api/duplicates/find', 'verb' => 'POST'],
       ['name' => 'duplicate_api#clear', 'url' => '/api/duplicates/clear', 'verb' => 'POST'],
       ['name' => 'duplicate_api#listFolders', 'url' => '/api/duplicates/folders', 'verb' => 'GET'],
       ['name' => 'duplicate_api#list', 'url' => '/api/duplicates/{type}', 'verb' => 'GET', 'requirements' => ['page' => '\d+', 'limit' => '\d+', 'onlyNonProtected' => 'true|false']],
       ['name' => 'duplicate_api#acknowledge', 'url' => '/api/duplicates/acknowledge/{hash}', 'verb' => 'POST'],
       ['name' => 'duplicate_api#unacknowledge', 'url' => '/api/duplicates/unacknowledge/{hash}', 'verb' => 'POST'],

       // Scan progress and user scan routes
       ['name' => 'scan_api#status', 'url' => '/api/scan/status', 'verb' => 'GET'],
       ['name' => 'scan_api#proPreview', 'url' => '/api/scan/pro-preview', 'verb' => 'GET'],
       ['name' => 'scan_api#start', 'url' => '/api/scan/start', 'verb' => 'POST'],

       // Settings routes
       ['name' => 'settings_api#list', 'url' => '/api/settings', 'verb' => 'GET'],
       ['name' => 'settings_api#save', 'url' => '/api/settings/{key}/{value}', 'verb' => 'POST'],

       // Origin folder routes
       ['name' => 'origin_folder_api#index', 'url' => '/api/origin-folders', 'verb' => 'GET'],
       ['name' => 'origin_folder_api#create', 'url' => '/api/origin-folders', 'verb' => 'POST'],
       ['name' => 'origin_folder_api#destroy', 'url' => '/api/origin-folders/{id}', 'verb' => 'DELETE'],

       // File routes
       ['name' => 'file_api#delete', 'url' => '/api/files/delete', 'verb' => 'POST'],

       // Empty folder cleanup routes
       ['name' => 'empty_folder_api#scan', 'url' => '/api/empty-folders/scan', 'verb' => 'POST'],
       ['name' => 'empty_folder_api#delete', 'url' => '/api/empty-folders/delete', 'verb' => 'POST'],

       // Excluded folder routes
       ['name' => 'excluded_folder#index', 'url' => '/api/excluded-folders', 'verb' => 'GET'],
       ['name' => 'excluded_folder#create', 'url' => '/api/excluded-folders', 'verb' => 'POST'],
       ['name' => 'excluded_folder#destroy', 'url' => '/api/excluded-folders/{id}', 'verb' => 'DELETE'],

       // Project routes
       ['name' => 'project_api#index', 'url' => '/api/projects', 'verb' => 'GET'],
       ['name' => 'project_api#show', 'url' => '/api/projects/{id}', 'verb' => 'GET'],
       ['name' => 'project_api#create', 'url' => '/api/projects', 'verb' => 'POST'],
       ['name' => 'project_api#update', 'url' => '/api/projects/{id}', 'verb' => 'PUT'],
       ['name' => 'project_api#destroy', 'url' => '/api/projects/{id}', 'verb' => 'DELETE'],
       ['name' => 'project_api#scan', 'url' => '/api/projects/{id}/scan', 'verb' => 'POST'],
       ['name' => 'project_api#duplicates', 'url' => '/api/projects/{id}/duplicates/{type}', 'verb' => 'GET', 'defaults' => ['type' => 'all']],
   ],
];
