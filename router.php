<?php
// Development server router: php -S localhost:3000 router.php
// Apache uses uploads/proofs/.htaccess instead.
$path=rawurldecode((string)parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH));
$path=str_replace('\\','/',$path);
if(preg_match('~(?:^|/)uploads/+proofs(?:/|$)~i',$path)){
    http_response_code(403);exit;
}
$root=realpath(__DIR__.'/uploads/proofs');
$file=realpath(__DIR__.'/'.$path);
if($root&&$file&&($file===$root||str_starts_with($file,$root.DIRECTORY_SEPARATOR))){http_response_code(403);exit;}
return false;
