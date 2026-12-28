<?php
return [
 'db'=>['host'=>getenv('DB_HOST')?:'127.0.0.1','port'=>getenv('DB_PORT')?:3306,
 'name'=>getenv('DB_NAME')?:'fids','user'=>getenv('DB_USER')?:'fids','password'=>getenv('DB_PASSWORD')?:''],
 'development'=>getenv('LOCAL_HTTP')==='1',
 'security'=>['challenge_key'=>getenv('FIDS_SECRET')?:''],
];
