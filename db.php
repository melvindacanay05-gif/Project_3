<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli("localhost", "mdacanay2", "mdacanay2", "mdacanay2");
$conn->set_charset("utf8mb4");