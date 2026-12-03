</main>
</div><!-- /.app-shell -->

<!-- confirmation dialog (used by data-confirm and App.confirm) -->
<div class="modal fade" id="confirmModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content">
  <div class="modal-body text-center p-4">
    <div class="empty-state p-0"><div class="ic" id="confirmIcon"><i class="fa-solid fa-triangle-exclamation"></i></div></div>
    <h5 class="mb-1" id="confirmTitle">Are you sure?</h5>
    <p class="text-muted mb-0 small" id="confirmText"></p>
  </div>
  <div class="modal-footer justify-content-center border-0 pt-0 pb-4 gap-2">
    <button type="button" class="btn btn-light border" data-bs-dismiss="modal" id="confirmNo">Cancel</button>
    <button type="button" class="btn btn-danger" id="confirmYes">Confirm</button>
  </div>
</div></div></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= asset('js/app.js') ?>"></script>
<?php foreach ($scripts ?? [] as $s): ?><script src="<?= asset('js/' . $s) ?>"></script><?php endforeach; ?>
</body>
</html>
