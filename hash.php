
<?php
$hashedPassword = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $password = $_POST["password"] ?? "";

    if (!empty($password)) {
        $hashedPassword = password_hash(
            $password,
            PASSWORD_DEFAULT
        );
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Password Hash Generator</title>
</head>
<body>

    <h2>Password Hash Generator</h2>

    <form method="POST">
        <input
            type="password"
            name="password"
            placeholder="Enter password"
            required
        >

        <button type="submit">Generate Hash</button>
    </form>

    <?php if (!empty($hashedPassword)): ?>
        <h3>Generated Hash:</h3>

        <textarea rows="4" cols="70" readonly><?=
            htmlspecialchars($hashedPassword)
        ?></textarea>
    <?php endif; ?>

</body>
</html>
