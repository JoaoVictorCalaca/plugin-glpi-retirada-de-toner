<?php

use GlpiPlugin\Tonerqr\Profile;

include '../../../inc/includes.php';

Session::checkLoginUser();

// Quem altera direitos de perfil precisa de UPDATE no direito "profile" do núcleo.
Session::checkRight('profile', UPDATE);

if (isset($_POST['update'], $_POST['profiles_id'])) {
    // O token CSRF é verificado pelo núcleo em todo POST (csrf_compliant).
    $profiles_id = (int) $_POST['profiles_id'];
    $profile     = new \Profile(); // perfil do núcleo (Profile sem barra é a classe do plugin)
    if ($profile->getFromDB($profiles_id)) {
        Profile::saveRights($profiles_id, (array) ($_POST['rights'] ?? []));
        Session::addMessageAfterRedirect(__('Direitos atualizados.', 'tonerqr'));
    }
}

Html::back();
