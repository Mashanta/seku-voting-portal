<?php
$conn = new mysqli("localhost", "root", "", "seku_voting");

if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$token = isset($_GET['token']) ? trim($_GET['token']) : '';
$status = "processing";
$user = null;
$error_message = "";

if ($token) {

    $stmt = $conn->prepare("SELECT * FROM users WHERE verification_token = ?");
    if (!$stmt) {
        die("Prepare failed: " . $conn->error);
    }

    $stmt->bind_param("s", $token);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {

        $user = $result->fetch_assoc();

        if ($user['is_verified'] == 1) {
            $status = "error";
            $error_message = "Already verified. Please login.";
        } else {

            $created = strtotime($user['created_at']);
            if ((time() - $created) > 86400) {
                $status = "error";
                $error_message = "Link expired.";
            } else {

                $update = $conn->prepare("UPDATE users SET is_verified = 1, verification_token = NULL WHERE id = ?");
                $update->bind_param("i", $user['id']);
                $update->execute();

                $status = "success";
            }
        }

    } else {
        $status = "error";
        $error_message = "Invalid token.";
    }

} else {
    $status = "error";
    $error_message = "No token provided.";
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Email Verification - SEKU Voting Portal</title>

<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;700&display=swap" rel="stylesheet">
<script src="https://unpkg.com/lucide@latest"></script>

<style>
body {
    margin:0;
    font-family: 'Inter', sans-serif;
    display:flex;
    background:#eef2f7;
}

/* SIDEBAR */
.sidebar {
    width:240px;
    background:#0b2a4a;
    color:white;
    height:100vh;
    padding:20px;
    position:fixed;
}

.main {
    margin-left:240px;
    width:100%;
    display:flex;
    justify-content:center;
    align-items:center;
}

/* BOX */
.verify-container {
    background:white;
    padding:40px;
    border-radius:15px;
    width:400px;
    text-align:center;
}

/* STATES */
.success {color:green;}
.error {color:red;}

/* CHATBOT */
.chat-container {
    position: fixed;
    right: 20px;
    bottom: 20px;
}

.chat-btn {
    width: 55px;
    height: 55px;
    background: #0b2a4a;
    border-radius: 50%;
    color: white;
    border: none;
    cursor: pointer;
}

.chat-box {
    display: none;
    width: 300px;
    height: 400px;
    background: white;
    position: absolute;
    bottom: 70px;
    right: 0;
    border-radius: 10px;
    padding: 10px;
    flex-direction: column;
}

.chat-box.active { display:flex; }

.chat-messages {
    flex:1;
    overflow:auto;
}

</style>
</head>

<body>
<!-- SIDEBAR -->
<div class="sidebar">
    <h2>SEKU Voting</h2>
</div>

<!-- MAIN -->
<div class="main">
    <div class="verify-container">

        <!-- PROCESSING -->
        <?php if($status == "processing"): ?>
            <h2>Verifying...</h2>
        <?php endif; ?>

        <!-- SUCCESS -->
        <?php if($status == "success"): ?>
            <h2 class="success">Email Verified ✅</h2>

            <p><b>Name:</b> <?php echo $user['first_name']." ".$user['last_name']; ?></p>
            <p><b>Email:</b> <?php echo $user['email']; ?></p>
            <p><b>Admission:</b> <?php echo $user['admission']; ?></p>

            <a href="login.html">Login Now</a>

            <!-- AUTO REDIRECT -->
            <?php header("refresh:5;url=login.html"); ?>
        <?php endif; ?>

        <!-- ERROR -->
        <?php if($status == "error"): ?>
            <h2 class="error">Verification Failed ❌</h2>
            <p><?php echo $error_message; ?></p>

            <p style="font-size:13px;color:#6b7280;margin-top:10px;">Contact ICT helpdesk at <strong>ict@seku.ac.ke</strong> for assistance.</p>
            <a href="login.php" style="display:inline-block;margin-top:12px;color:#0b2a4a;font-weight:600;">Return to Login</a>
        <?php endif; ?>

    </div>
</div>

<!-- CHATBOT -->
<div class="chat-container">

    <div class="chat-box" id="chatBox">
        <div class="chat-messages" id="chatMessages">
            <p><b>Bot:</b> Hello! How can I help?</p>
        </div>

        <input type="text" id="chatInput" placeholder="Type..." onkeypress="if(event.key==='Enter') sendMessage()">
    </div>

    <button class="chat-btn" onclick="toggleChat()">💬</button>
</div>

<script>
// CHAT TOGGLE
function toggleChat(){
    document.getElementById("chatBox").classList.toggle("active");
}

// SEND MESSAGE
function sendMessage(){
    let input = document.getElementById("chatInput");
    let msg = input.value;
    if(!msg) return;

    let box = document.getElementById("chatMessages");
    box.innerHTML += "<p><b>You:</b> "+msg+"</p>";

    setTimeout(()=>{
        box.innerHTML += "<p><b>Bot:</b> Try verifying or logging in.</p>";
    },1000);

    input.value="";
}
</script>

</body>
</html>