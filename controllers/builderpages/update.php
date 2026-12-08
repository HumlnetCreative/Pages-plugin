<?php if (!$this->fatalError): ?>
    <?= Form::open(['class' => 'layout', 'data-hucr-revision-editor' => '', 'data-page-id' => (int) $builderPage->id]) ?>
        <div data-hucr-fullscreen-host>
            <?= $this->makePartial('revision_status', [
                'builderPage' => $builderPage,
                'pageLockState' => $pageLockState,
                'pageReadOnly' => $pageReadOnly,
                'draftSourceVersion' => $draftSourceVersion,
            ]) ?>
            <fieldset class="layout-row hucr-revision-editor__fields" <?= $pageReadOnly ? 'disabled' : '' ?>>
                <?= $this->formRender() ?>
            </fieldset>
        </div>
        <?php if ($pageReadOnly): ?>
            <div class="form-buttons">
                <a href="<?= Backend::url('humlnetcreative/pages/builderpages') ?>">Zpět na seznam</a>
            </div>
        <?php endif ?>
        <?php if (!$pageReadOnly): ?>
            <button type="button" hidden data-hucr-heartbeat data-request="onHeartbeat" data-request-form="#hucr-editor-lock-form" data-request-data="page_id: <?= (int) $builderPage->id ?>"></button>
            <button type="button" hidden data-hucr-refresh-publication-preflight data-request="onRefreshPublicationPreflight" data-request-data="page_id: <?= (int) $builderPage->id ?>"></button>
        <?php endif ?>
    <?= Form::close() ?>
    <?php if (!$pageReadOnly): ?>
        <?= Form::open(['id' => 'hucr-editor-lock-form', 'hidden' => true]) ?>
        <?= Form::close() ?>
    <?php endif ?>
<?php else: ?>
    <p class="flash-message static error"><?= e(trans($this->fatalError)) ?></p>
    <p><a href="<?= Backend::url('humlnetcreative/pages/builderpages') ?>" class="btn btn-default">Zpět na seznam</a></p>
<?php endif ?>
