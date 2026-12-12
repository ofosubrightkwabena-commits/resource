<?php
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
            $request_path = $request_body['action'];

            foreach(self::$routes as $route){
                if($route['method'] === $request_method && $route['path'] === $request_path){
                    [$service,$action] = $route['process'];
                    unset($request_body['action']);
                    $service::$action($request_body);
                    return;
                }
            }

            http_response_code(404);
            echo json_encode(["error" => "Undefined route"]);
        }
    }
?>