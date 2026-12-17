<?php
/** Parent dashboard — included by dashboard.php */
$s = current_child();
$isParent = true;
if (!$s) {
    echo '<div class="panel">' . empty_state('people', 'No linked students', 'Your account is not linked to any student yet. Ask the college office to link your child to this login.') . '</div>';
    return;
}
$kids = my_children();
if (count($kids) > 1): ?>
    <div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
        <span class="small text-muted-2 me-1">Viewing</span>
        <nav class="seg">
            <?php foreach ($kids as $k): ?>
                <a class="seg-item<?= (int) $k['id'] === (int) $s['id'] ? ' active' : '' ?>" href="?child=<?= (int) $k['id'] ?>"><?= avatar($k['name'], $k['avatar'], 'xs') ?><?= e($k['name']) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
<?php endif;
require __DIR__ . '/_learner.php';
