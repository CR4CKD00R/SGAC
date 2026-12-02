<?php
// footer.php — Cierre del contenido y del documento.
?>
</main>
</div>
<div class="modal fade" id="modal-salir" tabindex="-1" aria-labelledby="modal-salir-titulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modal-salir-titulo">¿Cerrar la sesión?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p>Se cerrará tu sesión en el sistema.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <a class="btn btn-primary" href="<?= BASE_URL ?>logout.php">Salir</a>
            </div>
        </div>
    </div>
</div>
<div class="modal fade" id="modal-confirmar" tabindex="-1" aria-labelledby="modal-confirmar-titulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modal-confirmar-titulo">Confirmar</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p id="modal-confirmar-mensaje">¿Seguro?</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" class="btn btn-danger" id="modal-confirmar-aceptar">Aceptar</button>
            </div>
        </div>
    </div>
</div>
<script src="<?= BASE_URL ?>js/bootstrap.bundle.min.js"></script>
<script src="<?= BASE_URL ?>js/app.js<?= versionArchivo('js/app.js') ?>"></script>
</body>
</html>
