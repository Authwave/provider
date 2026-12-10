<?php
// Minimal FastCGI responder for the isolated nginx tests; never used in production.
$server = stream_socket_server("unix://" . $argv[1], $errno, $error);
if(!$server) throw new RuntimeException($error);
chmod($argv[1], 0666);
function exact($stream, int $length):string {
	$data = "";
	while(strlen($data) < $length) {
		$part = fread($stream, $length - strlen($data));
		if($part === false || $part === "") throw new RuntimeException("Incomplete FastCGI request");
		$data .= $part;
	}
	return $data;
}
function parameterLength(string $data, int &$offset):int {
	$value = ord($data[$offset]);
	if($value & 128) { $value = unpack("N", substr($data, $offset, 4))[1] & 0x7fffffff; $offset += 4; }
	else $offset++;
	return $value;
}
while($stream = stream_socket_accept($server, -1)) {
	$parameters = "";
	while(true) {
		$header = unpack("Cversion/Ctype/nrequest/nlength/Cpadding/Creserved", exact($stream, 8));
		$body = exact($stream, $header["length"]); exact($stream, $header["padding"]);
		if($header["type"] === 4) $parameters .= $body;
		if($header["type"] === 5 && $header["length"] === 0) break;
	}
	$values = [];
	for($offset = 0; $offset < strlen($parameters);) {
		$nameLength = parameterLength($parameters, $offset);
		$valueLength = parameterLength($parameters, $offset);
		$name = substr($parameters, $offset, $nameLength); $offset += $nameLength;
		$values[$name] = substr($parameters, $offset, $valueLength); $offset += $valueLength;
	}
	$body = "Content-Type: application/json\r\n\r\n" . json_encode($values);
	fwrite($stream, pack("CCnnCC", 1, 6, $header["request"], strlen($body), 0, 0) . $body);
	fwrite($stream, pack("CCnnCC", 1, 6, $header["request"], 0, 0, 0));
	fwrite($stream, pack("CCnnCC", 1, 3, $header["request"], 8, 0, 0) . str_repeat("\0", 8));
	fclose($stream);
}
