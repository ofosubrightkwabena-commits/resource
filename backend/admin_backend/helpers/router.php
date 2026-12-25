<?php
    require_once __DIR__ . '/json.php';

    class Router{
        public static array $routes = [];

        public static function post(string $path, array $processHandler){
            self::$routes[] = [
                'method' => 'POST',
                'path' => $path,
                'process' => $processHandler
            ];
        }

        public static function get(string $path, array $processHandler){
            self::$routes[] = [
                'method' => 'GET',
                'path' => $path,
                'process' => $processHandler
            ];
        }

        public static function dispatch(){
            $request_method = $_SERVER['REQUEST_METHOD'];
            $request_body = json_decode(file_get_contents('php://input'),true);

            if(!is_array($request_body) || !isset($request_body['action']) || !is_string($request_body['action'])){
                send_error("The request was not understood.", 400);
            }
            $request_path = $request_body['action'];

            foreach(self::$routes as $route){
                if($route['method'] === $request_method && $route['path'] === $request_path){
                    [$service,$action] = $route['process'];
                    unset($request_body['action']);
                    $service::$action($request_body);
                    return;
                }
            }

            send_error("Undefined route", 404);
        }
    }
?>
