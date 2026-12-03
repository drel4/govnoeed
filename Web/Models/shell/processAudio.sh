ovkRoot=$1
storageDir=$2
fileHash=$3
hashPart=$(echo $fileHash | cut -c1-2)
filename=$4
audioFile=$(mktemp)
temp=$(mktemp -d)

keyID=$5
key=$6
token=$7
seg=$8

# Optional quality overrides. Voice posts pass a low bitrate, sample rate and mono;
# omitted values keep the historical music behaviour untouched.
bitrate=${9:-}
sampleRate=${10:-44100}
channels=${11:-}

qualityArgs=()
if [ -n "$bitrate" ]; then
    qualityArgs+=(-b:a "$bitrate")
fi
if [ -n "$channels" ]; then
    qualityArgs+=(-ac "$channels")
fi

trap 'rm -f "$temp" "$audioFile"' EXIT

mkdir -p "$temp/$fileHash"_fragments
mkdir -p "$storageDir/$hashPart/$fileHash"_fragments
cd "$temp"

mv "$filename" "$audioFile"
ffmpeg -i "$audioFile" -f dash -encryption_scheme cenc-aes-ctr -encryption_key "$key" \
    -encryption_kid "$keyID" -map 0 -vn -c:a aac "${qualityArgs[@]}" -ar "$sampleRate" -seg_duration "$seg" \
    -use_timeline 1 -use_template 1 -init_seg_name "$fileHash"_fragments/0_0."\$ext\$" \
    -media_seg_name "$fileHash"_fragments/chunk"\$Number"%06d\$_"\$RepresentationID\$"."\$ext\$" -adaptation_sets 'id=0,streams=a' \
    "$fileHash.mpd"

# Keep the "original" export byte-for-byte compatible with what the player expects.
# Music is unchanged; voice posts get the same low-bitrate/mono treatment.
if [ -n "$bitrate" ]; then
    ffmpeg -i "$audioFile" -vn -c:a libmp3lame "${qualityArgs[@]}" -ar "$sampleRate" "original_$token.mp3"
else
    ffmpeg -i "$audioFile" -vn -ar "$sampleRate" "original_$token.mp3"
fi
mv "original_$token.mp3" "$fileHash"_fragments

mv "$fileHash"_fragments "$storageDir/$hashPart"
mv "$fileHash.mpd" "$storageDir/$hashPart"

cd ..
rm -rf "$temp"
rm -f "$audioFile"