<?php
$host = "localhost";
$user = "mdacanay2";
$pass = "mdacanay2";
$db   = "mdacanay2";

$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

echo "Cool! We are now connected to the server";
echo " | Server: " . $conn->server_info;
$conn->close();