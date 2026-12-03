$ovkRoot    = $args[0]
$storageDir = $args[1]
$fileHash   = $args[2]
$hashPart   = $fileHash.substring(0, 2)
$filename   = $args[3]
$audioFile  = [System.IO.Path]::GetTempFileName()
$temp       = [System.IO.Path]::GetTempFileName()

$keyID = $args[4]
$key   = $args[5]
$token = $args[6]
$seg   = $args[7]

# Optional quality overrides (voice posts use a low bitrate, 16 kHz and mono).
$bitrate    = if ($args.Count -gt 8)  { $args[8] }  else { "" }
$sampleRate = if ($args.Count -gt 9)  { $args[9] }  else { "44100" }
$channels   = if ($args.Count -gt 10) { $args[10] } else { "" }

$qualityArgs = @()
if ($bitrate)  { $qualityArgs += @("-b:a", $bitrate) }
if ($channels) { $qualityArgs += @("-ac", $channels) }

$shell = Get-WmiObject Win32_process -filter "ProcessId = $PID"
$shell.SetPriority(16384) # because there's no "nice" program in Windows we just set a lower priority for entire tree

Remove-Item $temp
Remove-Item $audioFile
New-Item -ItemType "directory" $temp
New-Item -ItemType "directory" ("$temp/$fileHash" + '_fragments')
New-Item -ItemType "directory" ("$storageDir/$hashPart/$fileHash" + '_fragments')
Set-Location -Path $temp

Move-Item $filename $audioFile
ffmpeg -i $audioFile -f dash -encryption_scheme cenc-aes-ctr -encryption_key $key `
    -encryption_kid $keyID -map 0:a -vn -c:a aac @qualityArgs -ar $sampleRate -seg_duration $seg `
    -use_timeline 1 -use_template 1 -init_seg_name ($fileHash + '_fragments/0_0.$ext$') `
    -media_seg_name ($fileHash + '_fragments/chunk$Number%06d$_$RepresentationID$.$ext$') -adaptation_sets 'id=0,streams=a' `
    "$fileHash.mpd"

if ($bitrate) {
    ffmpeg -i $audioFile -vn -c:a libmp3lame @qualityArgs -ar $sampleRate "original_$token.mp3"
} else {
    ffmpeg -i $audioFile -vn -ar $sampleRate "original_$token.mp3"
}
Move-Item "original_$token.mp3" ($fileHash + '_fragments')

Get-ChildItem -Path ($fileHash + '_fragments/*') | Move-Item -Destination ("$storageDir/$hashPart/$fileHash" + '_fragments')
Move-Item -Path ("$fileHash.mpd") -Destination "$storageDir/$hashPart"

cd ..
Remove-Item -Recurse $temp
Remove-Item $audioFile