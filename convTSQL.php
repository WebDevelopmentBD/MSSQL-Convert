<?php
if ($argc < 2) {
    fwrite(STDERR, "Usage: php {$argv[0]} input.sql [output.sql]\n");
    exit(2);
}

$inFile = $argv[1];
$outFile = isset($argv[2]) && strlen($argv[2]) ? $argv[2] : preg_replace('/\.sql$/i', '_converted.sql', $inFile, 1);
if ($outFile === $inFile) $outFile = $inFile . '_converted.sql';

$in = fopen($inFile, 'rb');
if (!$in) { fwrite(STDERR, "Cannot open input file: $inFile\n"); exit(3); }
$out = fopen($outFile, 'wb');
if (!$out) { fclose($in); fwrite(STDERR, "Cannot open output file: $outFile\n"); exit(4); }

$insideSingle = false;
$lineNo = 0;
$progressInterval = 1000;
$bufferedLiteral = '';

// return true if line begins with versioned directive we must preserve
function preserve_directive_start($line) {
    return preg_match('/^\/\!\d+(?:\s+)(?:SET\s+TIME_ZONE|SET\s+@OLD_FOREIGN_KEY_CHECKS|ALTER\s+TABLE)/i', $line) === 1;
}

// return true if comment contains keywords we should preserve
function should_preserve_comment($line) {
    return preg_match('/TIME_ZONE|FOREIGN_KEY|ALTER\s+TABLE/i', $line) === 1;
}

while (($line = fgets($in)) !== false) {
    $lineNo++;
    $trimLine = ltrim($line);

    if (!$insideSingle) {
        // handle single-line comments
        if (strpos($trimLine, '--') === 0 || strpos($trimLine, '//') === 0) {
            if (should_preserve_comment($line)) {
                fwrite($out, $line);
            }
            if ($lineNo % $progressInterval === 0) { fwrite(STDOUT, "Processed {$lineNo} lines...\n"); fflush($out); }
            continue;
        }

        // block comment start
        if (strpos($trimLine, '/*') === 0) {
            if (preserve_directive_start($trimLine) || should_preserve_comment($trimLine)) {
                // preserve versioned directive block: collect the block and apply conversions
                $block = $line;
                if (strpos($trimLine, '*/') === false) {
                    while (($blk = fgets($in)) !== false) {
                        $lineNo++;
                        $block .= $blk;
                        if (strpos($blk, '*/') !== false) break;
                        if ($lineNo % $progressInterval === 0) { fwrite(STDOUT, "Processed {$lineNo} lines...\n"); fflush($out); }
                    }
                }
                // apply conversions to the block
                if (strpos($block, '[') !== false) {
                    $block = preg_replace_callback('/\[(.*?)\]/', function($m){ return '`' . str_replace('`','``',$m[1]) . '`'; }, $block);
                }
                if (strpos($block, '"') !== false) {
                    $block = preg_replace_callback('/"([^"]*)"/', function($m){ return '`' . str_replace('`','``',$m[1]) . '`'; }, $block);
                }
                $block = preg_replace('/\b(dbo\.|\[dbo\]\.)/i', '', $block);
                fwrite($out, $block);
                if ($lineNo % $progressInterval === 0) { fwrite(STDOUT, "Processed {$lineNo} lines...\n"); fflush($out); }
                continue;
            } else {
                // skip block comment (consume until closing */ if needed)
                if (strpos($trimLine, '*/') === false) {
                    while (($blk = fgets($in)) !== false) {
                        $lineNo++;
                        if (strpos($blk, '*/') !== false) break;
                        if ($lineNo % $progressInterval === 0) { fwrite(STDOUT, "Processed {$lineNo} lines...\n"); fflush($out); }
                    }
                    if ($lineNo % $progressInterval === 0) { fwrite(STDOUT, "Processed {$lineNo} lines...\n"); fflush($out); }
                    continue;
                } else {
                    if ($lineNo % $progressInterval === 0) { fwrite(STDOUT, "Processed {$lineNo} lines...\n"); fflush($out); }
                    continue;
                }
            }
        }
    }

    $len = strlen($line);
    $outLine = '';
    for ($i = 0; $i < $len; $i++) {
        $ch = $line[$i];

        if (!$insideSingle && $ch === 'N') {
            $next = ($i + 1 < $len) ? $line[$i+1] : null;
            if ($next === "'") {
                $i++;
                $ch = "'";
                $insideSingle = true;
                $bufferedLiteral = '';
                $outLine .= $ch;
                continue;
            }
        }

        if ($ch === "'") {
            $next = ($i + 1 < $len) ? $line[$i+1] : null;
            if ($next === "'") {
                if ($insideSingle) {
                    $bufferedLiteral .= "''";
                    $i++;
                    continue;
                } else {
                    $outLine .= "''";
                    $i++;
                    continue;
                }
            } else {
                if ($insideSingle) {
                    $temp = str_replace("''", "'", str_replace(["\r","\n"], '', $bufferedLiteral));
                    $escaped = (strpos($temp, '\\') === false) ? str_replace("'", "''", $temp) : $temp;
                    $outLine .= $escaped;
                    $bufferedLiteral = '';
                    $insideSingle = false;
                    $outLine .= "'";
                    continue;
                } else {
                    $insideSingle = true;
                    $bufferedLiteral = '';
                    $outLine .= "'";
                    continue;
                }
            }
        }

        if ($insideSingle) {
            $bufferedLiteral .= $ch;
            continue;
        }

        if (!$insideSingle && $ch === '"') {
            $j = $i + 1;
            $found = false;
            while ($j < $len) {
                if ($line[$j] === '"') { $found = true; break; }
                $j++;
            }
            if ($found) {
                $outLine .= '`';
                if ($j > $i+1) $outLine .= substr($line, $i+1, $j - ($i+1));
                $outLine .= '`';
                $i = $j;
                continue;
            } else {
                $outLine .= '`';
                continue;
            }
        }

        $outLine .= $ch;
    }

    if (!$insideSingle) {
        $trim = trim($outLine);
        if (preg_match('/^GO;?$/i', $trim)) {
            if ($lineNo % $progressInterval === 0) { fwrite(STDOUT, "Processed {$lineNo} lines...\n"); fflush($out); }
            continue;
        }
        if (strpos($outLine, '[') !== false) {
            $outLine = preg_replace_callback('/\[(.*?)\]/', function($m){ return '`' . str_replace('`','``',$m[1]) . '`'; }, $outLine);
        }
        // Remove dbo schema prefix for MySQL compatibility
        $outLine = preg_replace('/\b(dbo\.|\[dbo\]\.)/i', '', $outLine);
    }

    fwrite($out, $outLine);

    if ($lineNo % $progressInterval === 0) { fwrite(STDOUT, "Processed {$lineNo} lines...\n"); fflush($out); }
}

if ($insideSingle && $bufferedLiteral !== '') {
    $temp = str_replace("''", "'", str_replace(["\r","\n"], '', $bufferedLiteral));
    $escaped = (strpos($temp, '\\') === false) ? str_replace("'", "''", $temp) : $temp;
    fwrite($out, $escaped . "'\n");
}

fclose($in);
fclose($out);

fwrite(STDOUT, "Conversion finished: {$inFile} -> {$outFile} (total lines: {$lineNo})\n");
exit(0);
