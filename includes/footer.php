        </main>
        <footer class="app-foot">
            <span>&copy; <?= date('Y') ?> <?= e(INSTITUTION_NAME) ?></span>
            <span><?= e(APP_NAME) ?> <?= e(APP_VERSION) ?></span>
        </footer>
    </div>
</div>

<div class="toast-stack" id="toastStack" aria-live="polite" aria-atomic="false"></div>

<div class="modal fade" id="confirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-body text-center pt-4">
                <div class="confirm-icon"><i class="bi bi-exclamation-triangle"></i></div>
                <h5 class="mt-3 mb-1" id="confirmTitle">Are you sure?</h5>
                <p class="text-muted-2 mb-0 small" id="confirmText">This action cannot be undone.</p>
            </div>
            <div class="modal-footer justify-content-center">
                <button type="button" class="btn btn-ghost" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmOk">Delete</button>
            </div>
        </div>
    </div>
</div>

<script>
    window.EDX = <?= json_encode([
        'base'    => BASE_URL,
        'csrf'    => csrf_token(),
        'flashes' => take_flashes(),
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
</script>
<script src="<?= e(asset('vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
<?php if (!empty($useCharts)): ?>
<script src="<?= e(asset('vendor/chartjs/chart.umd.min.js')) ?>"></script>
<?php endif; ?>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<?php foreach ($GLOBALS['__page_scripts'] ?? [] as $js): ?>
<script><?= $js ?></script>
<?php endforeach; ?>
</body>
</html>
