<?php

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method Not Allowed');
}

if (!defined('USERID') || USERID === '' || USERID === '[survey respondent]') {
    http_response_code(403);
    exit('Forbidden');
}

$project_id = (int) $module->getProjectId();
if ($project_id <= 0) {
    http_response_code(400);
    exit('Missing project context');
}

if (isset($_POST['projectId']) && $_POST['projectId'] !== '') {
    $requested_project_id = filter_var($_POST['projectId'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    if ($requested_project_id === false || $requested_project_id !== $project_id) {
        http_response_code(403);
        exit('Project mismatch');
    }
}

$project_settings = $module->framework->getProjectSettings($project_id);
if (empty($project_settings['active'])) {
    http_response_code(403);
    exit('Module is not active for this project');
}

$user = $module->framework->getUser();
$is_super_user = $user->isSuperUser();
$rights = $is_super_user ? null : (\REDCap::getUserRights(USERID)[strtolower(USERID)] ?? null); // includes the rights per form

if (!$is_super_user && empty($rights)) {
    http_response_code(403);
    exit('Insufficient permissions');
}

$has_design_rights = $is_super_user || $user->hasDesignRights($project_id);
if (
    !$has_design_rights &&
    ($module->getSystemSetting('restrict_to_designers_global') || empty($project_settings['allow_non_designers']))
) {
    http_response_code(403);
    exit('Insufficient permissions');
}

$migrating = $_POST['migrating'] ?? '';
$form_names = $_POST['formNames'] ?? null;
$source_event_id = filter_input(INPUT_POST, 'sourceEventId', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$target_event_id = filter_input(INPUT_POST, 'targetEventId', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
$record_id = $_POST['recordId'] ?? null;
$delete_source_raw = $_POST['deleteSourceData'] ?? 'false';

if ($migrating === 'field') {
    http_response_code(501);
    exit('not implemented');
}
if ($migrating !== 'event') {
    http_response_code(400);
    exit('Invalid migration type');
}

if ($source_event_id === false || $source_event_id === null || $target_event_id === false || $target_event_id === null) {
    http_response_code(400);
    exit('Invalid event ID');
}
if ($source_event_id === $target_event_id) {
    http_response_code(400);
    exit('Source and target events must differ');
}

if (!is_string($record_id) || $record_id === '') {
    http_response_code(400);
    exit('Invalid record ID');
}

if (!is_array($form_names) || empty($form_names)) {
    http_response_code(400);
    exit('Invalid form names');
}
$validated_forms = [];
foreach ($form_names as $form_name) {
    if (!is_string($form_name) || $form_name === '') {
        http_response_code(400);
        exit('Invalid form name');
    }
    $validated_forms[$form_name] = $form_name;
}
$form_names = array_values($validated_forms);

$delete_source_data = ($delete_source_raw === 'true');
if (!in_array($delete_source_raw, ['true', 'false'], true)) {
    http_response_code(400);
    exit('Invalid deleteSourceData value');
}

if ($delete_source_data && !$is_super_user && empty($rights['record_delete'])) {
    http_response_code(403);
    exit('Missing record delete rights');
}

// Validate both events belong to this project.
$event_result = $module->query(
    'SELECT em.event_id FROM redcap_events_metadata em
     INNER JOIN redcap_events_arms ea ON ea.arm_id = em.arm_id
     WHERE ea.project_id = ? AND em.event_id IN (?, ?)',
    [$project_id, $source_event_id, $target_event_id]
);
$valid_event_ids = [];
while ($row = $event_result->fetch_assoc()) {
    $valid_event_ids[(int) $row['event_id']] = true;
}
if (!isset($valid_event_ids[$source_event_id], $valid_event_ids[$target_event_id])) {
    http_response_code(403);
    exit('Event does not belong to this project');
}

// Validate all forms belong to this project and are designated on both source and target events.
$form_placeholders = implode(',', array_fill(0, count($form_names), '?'));
$form_result = $module->query(
    "SELECT ef.event_id, ef.form_name
     FROM redcap_events_forms ef
     INNER JOIN redcap_events_metadata em ON em.event_id = ef.event_id
     INNER JOIN redcap_events_arms ea ON ea.arm_id = em.arm_id
     INNER JOIN redcap_metadata m ON m.project_id = ea.project_id AND m.form_name = ef.form_name
     WHERE ea.project_id = ? AND ef.event_id IN (?, ?) AND ef.form_name IN ($form_placeholders)
     GROUP BY ef.event_id, ef.form_name",
    array_merge([$project_id, $source_event_id, $target_event_id], $form_names)
);

$forms_by_event = [
    $source_event_id => [],
    $target_event_id => [],
];
while ($row = $form_result->fetch_assoc()) {
    $forms_by_event[(int) $row['event_id']][$row['form_name']] = true;
}
foreach ($form_names as $form_name) {
    if (!isset($forms_by_event[$source_event_id][$form_name], $forms_by_event[$target_event_id][$form_name])) {
        http_response_code(403);
        exit('Form is not valid for the specified project and events');
    }
    if (!$is_super_user) {
        // View & edit. REDCap stores 130 and up for it since the per-form delete right exists; 1 and 3 are the old values.
        $form_right = $rights['forms'][$form_name] ?? '';
        $can_edit = method_exists('\UserRights', 'hasDataViewingRights')
            ? \UserRights::hasDataViewingRights($form_right, 'view-edit')
            : in_array((string) $form_right, ['1', '3'], true);
        if (!$can_edit) {
            http_response_code(403);
            exit('Insufficient form edit rights');
        }
    }
}

// Validate record exists in project and belongs to user's DAG if restricted.
$record_pk = REDCap::getRecordIdField();
$dag_params = [
    'project_id' => $project_id,
    'return_format' => 'array',
    'records' => [$record_id],
    'fields' => [$record_pk],
];
if (!$is_super_user && !empty($rights['group_id'])) {
    $dag_params['groups'] = [(int) $rights['group_id']];
}
$record_check = REDCap::getData($dag_params);
if (empty($record_check[$record_id])) {
    http_response_code(403);
    exit('Record not accessible');
}

$response = $module->moveEvent($source_event_id, $target_event_id, $record_id, $project_id, $form_names, $delete_source_data);
echo $response;

