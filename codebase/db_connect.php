<?php
$servername = "localhost";
$username = "xxxx";
$password = "xxxxxxxxxxxxxxxx";
$dbname = "users";

// Create connection
$conn = new mysqli($servername, $username, $password, $dbname);

// Check connection
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

?>
