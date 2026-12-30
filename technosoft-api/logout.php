<?php
// logout.php — POST /api/logout.php → destroy the server-side session

require "cors.php";
require "auth.php";

startSession();
$_SESSION = [];
session_destroy();

echo json_encode(["success" => true]);
