<?php
require_once dirname(__DIR__) . '/lib/speech_trace.php';


// Breeze stores voices as sn_<voicetype>_<hash>; CHIM names them by Skyrim voice type (femalenord, maleeventoned...).
// conf/breeze_voices.json maps one to the other (see scripts/gen-breeze-voices.py). Unknown types fall back by gender.
if (!function_exists('chimBreezeVoiceId')) {
	function chimBreezeVoiceId($voice, $gender = '') {
		static $map = null;
		if ($map === null) {
			$file = dirname(__DIR__) . '/conf/breeze_voices.json';
			$map = is_file($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
		}
		$voice = trim(strval($voice));
		if (preg_match('/^sn_/i', $voice) || empty($map)) return $voice;   // already a Breeze id, or no map available
		$type = preg_replace('/^voice_/', '', strtolower($voice));
		$type = preg_replace('/[^a-z0-9]/', '', $type);
		if ($type !== '' && isset($map[$type])) return $map[$type];
		$female = stripos($gender, 'female') !== false || ($gender === '' && strpos($type, 'female') !== false);
		return $map[$female ? 'femalenord' : 'malenord'] ?? $voice;
	}
}

$GLOBALS["TTS_IN_USE"]=function($textString, $mood , $stringforhash) {


		// Resolve API key: prefer API Badge 'OpenAI', fallback to TTS schema key
		$apiKey = '';
		try {
			if (!isset($GLOBALS["db"]) || !$GLOBALS["db"]) require_once(__DIR__ . "/../lib/{$GLOBALS["DBDRIVER"]}.class.php");
			if (!isset($GLOBALS["db"]) || !$GLOBALS["db"]) $GLOBALS["db"] = new sql();
			$row = $GLOBALS["db"]->fetchOne("SELECT api_key FROM core_api_badge WHERE lower(label)='openai' LIMIT 1");
			if (is_array($row) && !empty($row['api_key'])) $apiKey = trim($row['api_key']);
		} catch (Throwable $_e) {}
		if ($apiKey === '') $apiKey = $GLOBALS["TTS"]["openai"]["API_KEY"];

		// Cache 
		if (!isset($GLOBALS["AVOID_TTS_CACHE"]))
			if (file_exists(dirname((__FILE__)) . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav"))
				return chimTraceCachedTts(dirname((__FILE__)) . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav", 'openai');
	
	    $starTime = microtime(true);

		$url = $GLOBALS["TTS"]["openai"]["endpoint"]; //"https://api.openai.com/v1/audio/speech";

	// Request headers
	$headers = array(
		"Authorization: Bearer $apiKey",
		'Content-Type: application/json'
	);
	
	// Determine voice to use
	$voice = $GLOBALS["TTS"]["openai"]["voice"] ?? '';
	if (isset($GLOBALS["PATCH_OVERRIDE_VOICE"]) && !empty($GLOBALS["PATCH_OVERRIDE_VOICE"])) {
		$voice = $GLOBALS["PATCH_OVERRIDE_VOICE"];
	}
	$voice = chimBreezeVoiceId($voice, strval($GLOBALS["CHIM_CORE_CURRENT_NPC_DATA"]["gender"] ?? ''));
		
	// Request data
	$data = array(
		'input' => "$textString",
		'model' => $GLOBALS["TTS"]["openai"]["model_id"],
		'voice' => $voice,
		'style' => ($GLOBALS["TTS"]["openai"]["style"] ?? 0)+0
		);
		
		// Compatible shims may opt in to instructions with other model IDs.
		if ($GLOBALS["TTS"]["openai"]["model_id"] == "gpt-4o-mini-tts" || !empty($GLOBALS["TTS"]["openai"]["breeze_instructions"])) {
			$data["instructions"] = "";
			if ($mood && $mood != "default") {
				$data["instructions"] = "Emotion: $mood\n";
			}

			if (isset($GLOBALS["TTS"]["openai"]["instructions"]) && $GLOBALS["TTS"]["openai"]["instructions"]) {
				$data["instructions"] .= $GLOBALS["TTS"]["openai"]["instructions"];
			}
		}

		// Create stream context options
		$options = array(
			'http' => array(
				'method' => 'POST',
				'header' => implode("\r\n", $headers),
				'content' => json_encode($data),
				'timeout' => 25
			)
		);

		;
		// Create stream context
		$context = stream_context_create($options);

		// Send the request
		$response = file_get_contents($url, false, $context);

		// Handle the response
		if ($response !== false ) {
			// Handle the successful response
			//require_once(__DIR__.DIRECTORY_SEPARATOR."../lib/misc_utils_mp3riffer.php");
			$mp3Name=dirname((__FILE__)) . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".mp3";
			$wavName=dirname((__FILE__)) . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav";
			file_put_contents($mp3Name, trim($response));
			$startTimeTrans = microtime(true);
			if (substr($response, 0, 4) === "RIFF") {
				// Already WAV (Breeze shim): no ffmpeg needed. Write the raw bytes (trim() above would cut the trailing
				// zero bytes of the audio) and make the header sizes match the real length.
				$wav = $response;
				$len = strlen($wav);
				$pos = 12;
				while ($pos + 8 <= $len) {
					$chunkId = substr($wav, $pos, 4);
					$chunkSize = unpack('V', substr($wav, $pos + 4, 4))[1];
					if ($chunkId === 'data') {
						$wav = substr($wav, 0, $pos + 4) . pack('V', $len - $pos - 8) . substr($wav, $pos + 8);
						break;
					}
					$pos += 8 + $chunkSize + ($chunkSize & 1);
				}
				$wav = substr($wav, 0, 4) . pack('V', $len - 8) . substr($wav, 8);
				file_put_contents($wavName, $wav);
				@unlink($mp3Name);
			} else {
				shell_exec("ffmpeg -y -i $mp3Name -filter:a \"speechnorm=e=6:r=0.0001:l=1\" $wavName 2>/dev/null >/dev/null");
			}
			$endTimeTrans = microtime(true)-$startTimeTrans;
            //file_put_contents(dirname((__FILE__)) . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".mp3", trim($response));
			//$finalData=MP3toWav($response,strlen($response));
			//$size=strlen($finalData);
			//file_put_contents(
			//	dirname((__FILE__)) . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".wav"
			//	, $finalData); // Save the audio response to a file
			//
			
            file_put_contents(dirname((__FILE__)) . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".txt", trim($textString) . "\n\rtotal call time:" . (microtime(true) - $starTime) . " ms\n\r\n\rfunction tts($textString,$mood=\"cheerful\",$stringforhash)");
			$GLOBALS["DEBUG_DATA"][]=(microtime(true) - $starTime)." secs in openai tts call and $endTimeTrans microseconds in ffmpeg transcoding";
			return "soundcache/" . md5(trim($stringforhash)) . ".wav";
			
		} else {
			$textString.=print_r($http_response_header,true);
			file_put_contents(dirname((__FILE__)) . DIRECTORY_SEPARATOR . ".." . DIRECTORY_SEPARATOR . "soundcache/" . md5(trim($stringforhash)) . ".err", trim($textString));
            return false;
			
		}

};
