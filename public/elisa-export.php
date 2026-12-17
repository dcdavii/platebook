<?php
require __DIR__ . '/../includes/bootstrap.php';
$id = (int) ($_GET['id'] ?? 0);
redirect('calib-export.php' . ($id > 0 ? ('?id=' . $id) : ''));
