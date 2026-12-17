<?php
require __DIR__ . '/../includes/bootstrap.php';
$id = (int) ($_GET['id'] ?? 0);
redirect('calib-run.php' . ($id > 0 ? ('?id=' . $id) : ''));
