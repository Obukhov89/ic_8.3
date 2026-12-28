<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require 'path/to/PHPMailer/src/Exception.php';
require 'path/to/PHPMailer/src/PHPMailer.php';
require 'path/to/PHPMailer/src/SMTP.php';

//Create an instance; passing `true` enables exceptions
$mail = new PHPMailer(true);

try {
    //Server settings
    $mail->SMTPDebug = 1;
    $mail->isSMTP();
    $mail->Host       = 'connect.smtp.bz';
    $mail->SMTPAuth   = true;
    $mail->Username   = 'YOU_SMTP_USERNAME';
    $mail->Password   = 'YOU_SMTP_PASSWORD';
    $mail->SMTPSecure = 'tls';
    $mail->Port       = 25;

    $mail->SMTPOptions = array(
        'ssl' => array(
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true
        )
    );

    //Recipients
    $mail->setFrom('info@mycompany.com', 'My Name');
    $mail->addAddress('postmasterbz@mail.ru', 'Joe User');

    //Content
    $mail->isHTML(true);
    $mail->Subject = 'My letter subject';
    $mail->Body    = '<html>This is the HTML message body</html>';

    $mail->send();
    echo 'Message has been sent';

} catch (Exception $e) {
    echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
}