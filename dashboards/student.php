<?php
/** Student dashboard — included by dashboard.php */
$s = viewer_student();
$isParent = false;
if (!$s) {
    echo '<div class="panel">' . empty_state('person-x', 'Student profile missing', 'Your account is not linked to a student record. Contact the administrator.') . '</div>';
    return;
}
require __DIR__ . '/_learner.php';
