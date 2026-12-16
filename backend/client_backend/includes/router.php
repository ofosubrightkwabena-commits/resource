<?php
    require_once __DIR__ . '/json.php';

    class Router{
        public static array $routes = [];

        public static function post($path,$processHandler){
            self::$routes[] = [
                'method' => 'POST',
                'path' => $path,
                'process' => $processHandler
            ];
        }

        public static function get($path,$processHandler){
            self::$routes[] = [
                'method' => 'GET',
                'path' => $path,
                'process' => $processHandler
            ];
        }

        public static function dispatch(){
            $request_method = $_SERVER['REQUEST_METHOD'];
            $request_path = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

            foreach(self::$routes as $route){
                if($route['method'] === $request_method && $route['path'] === $request_path){
                    [$service,$action] = $route['process'];
                    $service::$action();
                    return;
                }
            }

            send_json(["success" => false, "error" => "Undefined route"], 404);
        }
    }
?>