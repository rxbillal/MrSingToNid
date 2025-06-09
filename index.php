<?php
require 'vendor/autoload.php';

use Smalot\PdfParser\Parser;

// Only set JSON header for AJAX requests
if (isset($_POST['ajax']) || (isset($_POST['upload']) && isset($_FILES['pdfFile']))) {
    header('Content-Type: application/json');
}

if (isset($_POST['upload']) && isset($_FILES['pdfFile'])) {
    function cleanAddress($addressText) {
        if (!$addressText) return null;
        $lines = explode("\n", trim($addressText));
        $keys = ['Division', 'District', 'Upozila', 'Union/Ward', 'Mouza/Moholla', 'Village/Road', 'Post Office', 'Postal Code', 'Region', 'RMO'];
        $cleaned = [];
        foreach ($lines as $line) {
            foreach ($keys as $key) {
                if (strpos($line, $key) !== false) {
                    preg_match("/$key\s*[:\s]*(.*?)(\t|$)/u", $line, $matches);
                    if (!empty($matches[1])) {
                        $cleaned[$key] = trim($matches[1]);
                    }
                }
            }
        }
        return $cleaned;
    }

    function formatAddress($address) {
        if (!$address) return "ঠিকানা: তথ্য পাওয়া যায়নি";
        $formattedAddress = "";
        $formattedAddress .= isset($address['Mouza/Moholla']) ? "বাসা/হোল্ডিং: {$address['Mouza/Moholla']}, " : '';
        $formattedAddress .= isset($address['Village/Road']) && $address['Village/Road'] !== $address['Mouza/Moholla'] ? "গ্রাম/রাস্তা: {$address['Village/Road']}, " : '';
        $formattedAddress .= isset($address['Post Office']) ? "ডাকঘর: {$address['Post Office']}-{$address['Postal Code']}, " : '';
        $formattedAddress .= isset($address['Upozila']) ? "{$address['Upozila']}, " : '';
        $formattedAddress .= isset($address['District']) ? "{$address['District']}, " : '';
        $formattedAddress .= isset($address['Region']) ? "{$address['Region']}" : '';
        return rtrim($formattedAddress, ', ') ?: "ঠিকানা: তথ্য পাওয়া যায়নি";
    }

    // Enhanced image extraction function for shared hosting
    function extractImagesFromPDF($pdfPath, $outputDir) {
        $extractedImages = [];
        
        try {
            // Method 1: Try using Imagick if available
            if (extension_loaded('imagick')) {
                $extractedImages = extractWithImagick($pdfPath, $outputDir);
                if (!empty($extractedImages)) {
                    return $extractedImages;
                }
            }
            
            // Method 2: Try using GD with PDF to image conversion
            $extractedImages = extractWithGD($pdfPath, $outputDir);
            if (!empty($extractedImages)) {
                return $extractedImages;
            }
            
            // Method 3: Try parsing PDF directly for embedded images
            $extractedImages = extractEmbeddedImages($pdfPath, $outputDir);
            
        } catch (Exception $e) {
            error_log("Image extraction error: " . $e->getMessage());
        }
        
        return $extractedImages;
    }

    // Method 1: Extract using Imagick
    function extractWithImagick($pdfPath, $outputDir) {
        $images = [];
        
        try {
            $imagick = new Imagick();
            $imagick->setResolution(150, 150);
            $imagick->readImage($pdfPath . '[0]'); // Read first page only
            $imagick->setImageFormat('png');
            $imagick->setImageBackgroundColor('white');
            $imagick->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
            
            $outputPath = $outputDir . 'page_0.png';
            $imagick->writeImage($outputPath);
            $imagick->destroy();
            
            if (file_exists($outputPath)) {
                // Now extract individual images from the page image
                $images = detectAndExtractImages($outputPath, $outputDir);
            }
            
        } catch (Exception $e) {
            error_log("Imagick extraction failed: " . $e->getMessage());
        }
        
        return $images;
    }

    // Method 2: Extract using GD (fallback)
    function extractWithGD($pdfPath, $outputDir) {
        $images = [];
        
        try {
            // This method works by converting PDF to images using available tools
            // For shared hosting, we'll try a different approach
            
            // Read PDF and look for embedded images in the raw data
            $pdfContent = file_get_contents($pdfPath);
            $images = extractImagesFromPDFContent($pdfContent, $outputDir);
            
        } catch (Exception $e) {
            error_log("GD extraction failed: " . $e->getMessage());
        }
        
        return $images;
    }

    // Method 3: Extract embedded images directly from PDF content
    function extractImagesFromPDFContent($pdfContent, $outputDir) {
        $images = [];
        $imageCount = 0;
        
        try {
            // Look for JPEG images
            if (preg_match_all('/\xFF\xD8\xFF.*?\xFF\xD9/s', $pdfContent, $jpegMatches)) {
                foreach ($jpegMatches[0] as $jpegData) {
                    $filename = $outputDir . 'image_' . $imageCount . '.jpg';
                    if (file_put_contents($filename, $jpegData)) {
                        // Verify it's a valid image
                        $imageInfo = getimagesize($filename);
                        if ($imageInfo !== false && $imageInfo[0] > 50 && $imageInfo[1] > 50) {
                            $images[] = $filename;
                            $imageCount++;
                        } else {
                            unlink($filename); // Remove invalid image
                        }
                    }
                }
            }
            
            // Look for PNG images
            if (preg_match_all('/\x89PNG\r\n\x1a\n.*?IEND\xaeB`\x82/s', $pdfContent, $pngMatches)) {
                foreach ($pngMatches[0] as $pngData) {
                    $filename = $outputDir . 'image_' . $imageCount . '.png';
                    if (file_put_contents($filename, $pngData)) {
                        // Verify it's a valid image
                        $imageInfo = getimagesize($filename);
                        if ($imageInfo !== false && $imageInfo[0] > 50 && $imageInfo[1] > 50) {
                            $images[] = $filename;
                            $imageCount++;
                        } else {
                            unlink($filename); // Remove invalid image
                        }
                    }
                }
            }
            
            // Advanced method: Parse PDF structure for image objects
            $advancedImages = parseAdvancedPDFImages($pdfContent, $outputDir, $imageCount);
            $images = array_merge($images, $advancedImages);
            
        } catch (Exception $e) {
            error_log("Direct extraction failed: " . $e->getMessage());
        }
        
        return $images;
    }

    // Advanced PDF image parsing
    function parseAdvancedPDFImages($pdfContent, $outputDir, $startCount = 0) {
        $images = [];
        $imageCount = $startCount;
        
        try {
            // Look for PDF image objects
            if (preg_match_all('/stream\s*(.*?)\s*endstream/s', $pdfContent, $streamMatches)) {
                foreach ($streamMatches[1] as $streamData) {
                    // Check if this stream contains image data
                    if (strpos($streamData, '/Filter') !== false && 
                        (strpos($streamData, '/DCTDecode') !== false || strpos($streamData, '/FlateDecode') !== false)) {
                        
                        // Try to extract and decode the image
                        $decodedImage = decodeImageStream($streamData);
                        if ($decodedImage) {
                            $filename = $outputDir . 'extracted_' . $imageCount . '.jpg';
                            if (file_put_contents($filename, $decodedImage)) {
                                $imageInfo = getimagesize($filename);
                                if ($imageInfo !== false && $imageInfo[0] > 50 && $imageInfo[1] > 50) {
                                    $images[] = $filename;
                                    $imageCount++;
                                } else {
                                    unlink($filename);
                                }
                            }
                        }
                    }
                }
            }
        } catch (Exception $e) {
            error_log("Advanced parsing failed: " . $e->getMessage());
        }
        
        return $images;
    }

    // Decode image stream from PDF
    function decodeImageStream($streamData) {
        try {
            // Remove any whitespace and control characters
            $cleanData = preg_replace('/[^\x20-\x7E]/', '', $streamData);
            
            // Look for JPEG markers
            if (strpos($cleanData, 'JFIF') !== false || strpos($cleanData, 'Exif') !== false) {
                // Try to find JPEG data
                $start = strpos($streamData, "\xFF\xD8");
                $end = strrpos($streamData, "\xFF\xD9");
                
                if ($start !== false && $end !== false && $end > $start) {
                    return substr($streamData, $start, $end - $start + 2);
                }
            }
            
            // Try base64 decoding if it looks like encoded data
            if (preg_match('/^[A-Za-z0-9+\/=\s]+$/', $cleanData)) {
                $decoded = base64_decode(str_replace([' ', "\n", "\r", "\t"], '', $cleanData));
                if ($decoded && substr($decoded, 0, 2) === "\xFF\xD8") {
                    return $decoded;
                }
            }
            
        } catch (Exception $e) {
            error_log("Stream decoding failed: " . $e->getMessage());
        }
        
        return false;
    }

    // Detect and extract images from a page image
    function detectAndExtractImages($pageImagePath, $outputDir) {
        $images = [];
        
        try {
            if (!extension_loaded('gd')) {
                return $images;
            }
            
            $pageImage = imagecreatefrompng($pageImagePath);
            if (!$pageImage) return $images;
            
            $width = imagesx($pageImage);
            $height = imagesy($pageImage);
            
            // Define regions where images are typically located in NID cards
            $regions = [
                ['x' => (int)($width * 0.7), 'y' => (int)($height * 0.15), 'w' => (int)($width * 0.25), 'h' => (int)($height * 0.35)], // Photo
                ['x' => (int)($width * 0.7), 'y' => (int)($height * 0.55), 'w' => (int)($width * 0.25), 'h' => (int)($height * 0.15)]  // Signature
            ];
            
            foreach ($regions as $index => $region) {
                $croppedImage = imagecreatetruecolor($region['w'], $region['h']);
                $white = imagecolorallocate($croppedImage, 255, 255, 255);
                imagefill($croppedImage, 0, 0, $white);
                
                imagecopy($croppedImage, $pageImage, 0, 0, $region['x'], $region['y'], $region['w'], $region['h']);
                
                $filename = $outputDir . 'region_' . $index . '.png';
                if (imagepng($croppedImage, $filename)) {
                    // Check if this region actually contains meaningful content
                    if (hasImageContent($filename)) {
                        $images[] = $filename;
                    } else {
                        unlink($filename);
                    }
                }
                
                imagedestroy($croppedImage);
            }
            
            imagedestroy($pageImage);
            
        } catch (Exception $e) {
            error_log("Image detection failed: " . $e->getMessage());
        }
        
        return $images;
    }

    // Check if image has meaningful content (not just white/blank)
    function hasImageContent($imagePath) {
        try {
            if (!extension_loaded('gd')) return true; // Assume yes if we can't check
            
            $image = imagecreatefrompng($imagePath);
            if (!$image) return false;
            
            $width = imagesx($image);
            $height = imagesy($image);
            $sampleSize = min(50, $width, $height);
            
            $colorVariance = 0;
            $pixelCount = 0;
            
            // Sample pixels to check for variance
            for ($x = 0; $x < $width; $x += max(1, (int)($width / $sampleSize))) {
                for ($y = 0; $y < $height; $y += max(1, (int)($height / $sampleSize))) {
                    $rgb = imagecolorat($image, $x, $y);
                    $r = ($rgb >> 16) & 0xFF;
                    $g = ($rgb >> 8) & 0xFF;
                    $b = $rgb & 0xFF;
                    
                    // Calculate grayscale value
                    $gray = (int)(0.299 * $r + 0.587 * $g + 0.114 * $b);
                    $colorVariance += abs($gray - 255); // Distance from white
                    $pixelCount++;
                }
            }
            
            imagedestroy($image);
            
            // If average variance is low, it's likely a blank image
            $avgVariance = $pixelCount > 0 ? $colorVariance / $pixelCount : 0;
            return $avgVariance > 10; // Threshold for meaningful content
            
        } catch (Exception $e) {
            return true; // Assume yes if check fails
        }
    }

    $uploadDir = __DIR__ . '/uploads/';
    $imageDir = $uploadDir . 'images/';

    if (!file_exists($uploadDir)) mkdir($uploadDir, 0755, true);
    if (!file_exists($imageDir)) mkdir($imageDir, 0755, true);

    try {
        // Validate file upload
        if ($_FILES['pdfFile']['error'] !== UPLOAD_ERR_OK) {
            throw new Exception('File upload failed with error code: ' . $_FILES['pdfFile']['error']);
        }

        // Validate file type
        $fileInfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($fileInfo, $_FILES['pdfFile']['tmp_name']);
        finfo_close($fileInfo);
        
        if ($mimeType !== 'application/pdf') {
            throw new Exception('Invalid file type. Only PDF files are allowed.');
        }

        // Validate file size (10MB limit)
        if ($_FILES['pdfFile']['size'] > 10 * 1024 * 1024) {
            throw new Exception('File size exceeds 10MB limit.');
        }

        $tmpName = $_FILES['pdfFile']['tmp_name'];
        $originalName = basename($_FILES['pdfFile']['name']);
        $fileNameOnly = pathinfo($originalName, PATHINFO_FILENAME);
        $uniqueId = uniqid();
        $targetPdf = $uploadDir . $uniqueId . '.pdf';

        if (!move_uploaded_file($tmpName, $targetPdf)) {
            throw new Exception('Failed to move uploaded file.');
        }

        $parser = new Parser();
        $pdf = $parser->parseFile($targetPdf);
        $textContent = $pdf->getText();

        // Extract images using shared hosting compatible method
        $uniqueImageDir = $imageDir . $uniqueId . '/';
        if (!file_exists($uniqueImageDir)) {
            mkdir($uniqueImageDir, 0755, true);
        }

        $extractedImages = extractImagesFromPDF($targetPdf, $uniqueImageDir);
        $photoPath = $signPath = null;

        if (count($extractedImages) > 0) {
            // Sort images by size to identify photo and signature
            $imageSizes = [];
            foreach ($extractedImages as $img) {
                if (file_exists($img)) {
                    $size = getimagesize($img);
                    if ($size !== false) {
                        $imageSizes[$img] = $size[0] * $size[1];
                    }
                }
            }
            
            if (!empty($imageSizes)) {
                arsort($imageSizes);
                $sortedImages = array_keys($imageSizes);
                
                // Copy largest image as photo
                if (isset($sortedImages[0])) {
                    $photoExt = pathinfo($sortedImages[0], PATHINFO_EXTENSION);
                    $photoPath = 'uploads/images/' . $uniqueId . '/' . $fileNameOnly . '_photo.' . $photoExt;
                    $photoFullPath = $uploadDir . 'images/' . $uniqueId . '/' . $fileNameOnly . '_photo.' . $photoExt;
                    copy($sortedImages[0], $photoFullPath);
                }
                
                // Copy second largest as signature
                if (isset($sortedImages[1])) {
                    $signExt = pathinfo($sortedImages[1], PATHINFO_EXTENSION);
                    $signPath = 'uploads/images/' . $uniqueId . '/' . $fileNameOnly . '_sign.' . $signExt;
                    $signFullPath = $uploadDir . 'images/' . $uniqueId . '/' . $fileNameOnly . '_sign.' . $signExt;
                    copy($sortedImages[1], $signFullPath);
                }
            }
        }

        // Extract text fields
        $fields = ['National ID', 'Pin', 'Voter No', 'Name\\(Bangla\\)', 'Name\\(English\\)', 'Date of Birth', 'Birth Place', 'Father Name', 'Mother Name', 'Spouse Name', 'Gender', 'Occupation', 'Blood Group'];
        $data1 = [];
        foreach ($fields as $field) {
            preg_match("/$field\s*[:\s]*(.*?)(\n|$)/u", $textContent, $matches);
            $data1[trim(str_replace('\\', '', $field))] = htmlspecialchars(trim($matches[1] ?? ''), ENT_QUOTES, 'UTF-8');
        }

        preg_match("/Present Address\s*[:\s]*(.*?)(Permanent Address|$)/su", $textContent, $presentAddressMatches);
        preg_match("/Permanent Address\s*[:\s]*(.*?)(Foreign Address|$)/su", $textContent, $permanentAddressMatches);

        $presentAddress = $presentAddressMatches[1] ?? null;
        $permanentAddress = $permanentAddressMatches[1] ?? null;

        $data2 = [
            'Present Address' => formatAddress(cleanAddress($presentAddress)),
            'Permanent Address' => formatAddress(cleanAddress($permanentAddress)),
        ];

        $finalData = array_merge($data1, $data2);
        foreach ($finalData as $key => $value) {
            if (empty($value)) {
                $finalData[$key] = strpos($key, 'Address') !== false ? "ঠিকানা: তথ্য পাওয়া যায়নি" : "তথ্য পাওয়া যায়নি";
            }
        }

        // Clean up temporary PDF file
        unlink($targetPdf);

        echo json_encode([
            "status" => "success",
            "data" => [
                "nid" => $finalData['National ID'],
                "pin" => $finalData['Pin'],
                "voter_no" => $finalData['Voter No'],
                "name_bn" => $finalData['Name(Bangla)'],
                "name_en" => $finalData['Name(English)'],
                "date_of_birth" => $finalData['Date of Birth'],
                "birth_place" => $finalData['Birth Place'],
                "father" => $finalData['Father Name'],
                "mother" => $finalData['Mother Name'],
                "spouse" => $finalData['Spouse Name'],
                "gender" => $finalData['Gender'],
                "occupation" => $finalData['Occupation'],
                "blood_group" => $finalData['Blood Group'],
                "present_address" => $finalData['Present Address'],
                "permanent_address" => $finalData['Permanent Address'],
                "photo" => $photoPath,
                "signature" => $signPath
            ],
            "message" => "তথ্য ও ছবি সফলভাবে প্রাপ্ত হয়েছে।",
            "debug_info" => [
                "images_found" => count($extractedImages),
                "extraction_method" => extension_loaded('imagick') ? 'Imagick' : (extension_loaded('gd') ? 'GD + Direct' : 'Direct only')
            ]
        ]);

    } catch (Exception $e) {
        // Clean up on error
        if (isset($targetPdf) && file_exists($targetPdf)) {
            unlink($targetPdf);
        }
        
        echo json_encode([
            "status" => "error",
            "message" => $e->getMessage()
        ]);
    }
} else {
    // Display upload form if not submitted
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>PDF Data Extractor</title>
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
        <style>
            * {
                margin: 0;
                padding: 0;
                box-sizing: border-box;
            }

            body {
                font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                min-height: 100vh;
                padding: 20px;
            }

            .main-container {
                max-width: 1200px;
                margin: 0 auto;
            }

            .upload-container {
                background: rgba(255, 255, 255, 0.95);
                backdrop-filter: blur(10px);
                border-radius: 20px;
                box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
                padding: 40px;
                max-width: 500px;
                margin: 0 auto 30px;
                text-align: center;
                position: relative;
            }

            .data-container {
                background: rgba(255, 255, 255, 0.95);
                backdrop-filter: blur(10px);
                border-radius: 20px;
                box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
                padding: 40px;
                display: none;
                margin-top: 30px;
            }

            .data-container.show {
                display: block;
            }

            .header {
                margin-bottom: 30px;
            }

            .header h1 {
                color: #2c3e50;
                font-size: 2.2rem;
                margin-bottom: 10px;
                font-weight: 600;
            }

            .header p {
                color: #7f8c8d;
                font-size: 1rem;
                margin-bottom: 5px;
            }

            .upload-area {
                border: 3px dashed #3498db;
                border-radius: 15px;
                padding: 40px 20px;
                margin-bottom: 30px;
                background: rgba(52, 152, 219, 0.05);
                transition: all 0.3s ease;
                cursor: pointer;
                position: relative;
                overflow: hidden;
            }

            .upload-area:hover {
                border-color: #2980b9;
                background: rgba(52, 152, 219, 0.1);
                transform: translateY(-2px);
            }

            .upload-area.dragover {
                border-color: #27ae60;
                background: rgba(39, 174, 96, 0.1);
            }

            .upload-icon {
                font-size: 4rem;
                color: #3498db;
                margin-bottom: 20px;
                transition: all 0.3s ease;
            }

            .upload-area:hover .upload-icon {
                transform: scale(1.1);
                color: #2980b9;
            }

            .upload-text {
                color: #2c3e50;
                font-size: 1.1rem;
                margin-bottom: 10px;
                font-weight: 500;
            }

            .upload-subtext {
                color: #7f8c8d;
                font-size: 0.9rem;
            }

            #pdfFile {
                display: none;
            }

            .file-info {
                background: #f8f9fa;
                border-radius: 10px;
                padding: 15px;
                margin-bottom: 20px;
                display: none;
                text-align: left;
            }

            .file-info.show {
                display: block;
            }

            .file-name {
                font-weight: 600;
                color: #2c3e50;
                margin-bottom: 5px;
            }

            .file-size {
                color: #7f8c8d;
                font-size: 0.9rem;
            }

            .submit-btn {
                background: linear-gradient(45deg, #3498db, #2980b9);
                color: white;
                border: none;
                padding: 15px 40px;
                border-radius: 50px;
                font-size: 1.1rem;
                font-weight: 600;
                cursor: pointer;
                transition: all 0.3s ease;
                box-shadow: 0 5px 15px rgba(52, 152, 219, 0.3);
                display: none;
            }

            .submit-btn:hover {
                transform: translateY(-2px);
                box-shadow: 0 8px 25px rgba(52, 152, 219, 0.4);
            }

            .submit-btn:active {
                transform: translateY(0);
            }

            .submit-btn.show {
                display: inline-block;
            }

            .loading {
                display: none;
                align-items: center;
                justify-content: center;
                gap: 10px;
                color: #3498db;
                font-weight: 500;
            }

            .loading.show {
                display: flex;
            }

            .spinner {
                width: 20px;
                height: 20px;
                border: 2px solid #ecf0f1;
                border-top: 2px solid #3498db;
                border-radius: 50%;
                animation: spin 1s linear infinite;
            }

            @keyframes spin {
                0% { transform: rotate(0deg); }
                100% { transform: rotate(360deg); }
            }

            .result {
                margin-top: 20px;
                padding: 15px;
                border-radius: 10px;
                display: none;
            }

            .result.success {
                background: #d4edda;
                border: 1px solid #c3e6cb;
                color: #155724;
            }

            .result.error {
                background: #f8d7da;
                border: 1px solid #f5c6cb;
                color: #721c24;
            }

            .result.show {
                display: block;
            }

            .features {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
                gap: 15px;
                margin-top: 30px;
            }

            .feature {
                text-align: center;
                padding: 15px;
                background: rgba(52, 152, 219, 0.05);
                border-radius: 10px;
                border: 1px solid rgba(52, 152, 219, 0.1);
            }

            .feature i {
                font-size: 1.5rem;
                color: #3498db;
                margin-bottom: 8px;
            }

            .feature span {
                display: block;
                font-size: 0.85rem;
                color: #2c3e50;
                font-weight: 500;
            }

            /* Data Display Styles */
            .data-header {
                text-align: center;
                margin-bottom: 40px;
                padding-bottom: 20px;
                border-bottom: 2px solid #ecf0f1;
            }

            .data-header h2 {
                color: #2c3e50;
                font-size: 1.8rem;
                margin-bottom: 10px;
            }

            .data-header .status {
                background: #d4edda;
                color: #155724;
                padding: 8px 20px;
                border-radius: 20px;
                display: inline-block;
                font-weight: 500;
            }

            .nid-card {
                display: grid;
                grid-template-columns: 1fr 200px;
                gap: 30px;
                margin-bottom: 30px;
            }

            .card-info {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 20px;
            }

            .info-group {
                background: #f8f9fa;
                padding: 20px;
                border-radius: 10px;
                border-left: 4px solid #3498db;
            }

            .info-group h3 {
                color: #2c3e50;
                font-size: 1.1rem;
                margin-bottom: 15px;
                display: flex;
                align-items: center;
                gap: 8px;
            }

            .info-item {
                margin-bottom: 12px;
                display: flex;
                flex-direction: column;
            }

            .info-item:last-child {
                margin-bottom: 0;
            }

            .info-label {
                color: #7f8c8d;
                font-size: 0.85rem;
                font-weight: 500;
                text-transform: uppercase;
                letter-spacing: 0.5px;
                margin-bottom: 4px;
            }

            .info-value {
                color: #2c3e50;
                font-size: 1rem;
                font-weight: 500;
                word-wrap: break-word;
            }

            .photo-section {
                display: flex;
                flex-direction: column;
                gap: 20px;
            }

            .photo-box, .signature-box {
                background: #f8f9fa;
                border: 2px dashed #bdc3c7;
                border-radius: 10px;
                padding: 20px;
                text-align: center;
                position: relative;
            }

            .photo-box img, .signature-box img {
                max-width: 100%;
                max-height: 150px;
                border-radius: 8px;
                box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
            }

            .photo-placeholder, .signature-placeholder {
                color: #7f8c8d;
                font-size: 0.9rem;
                padding: 40px 20px;
            }

            .address-section {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 20px;
                margin-top: 20px;
            }

            .address-box {
                background: #f8f9fa;
                padding: 20px;
                border-radius: 10px;
                border-left: 4px solid #e74c3c;
            }

            .address-box h4 {
                color: #2c3e50;
                margin-bottom: 15px;
                display: flex;
                align-items: center;
                gap: 8px;
            }

            .address-text {
                color: #34495e;
                line-height: 1.6;
                font-size: 0.95rem;
            }

            .action-buttons {
                text-align: center;
                margin-top: 30px;
                padding-top: 20px;
                border-top: 2px solid #ecf0f1;
            }

            .btn {
                background: linear-gradient(45deg, #3498db, #2980b9);
                color: white;
                border: none;
                padding: 12px 30px;
                border-radius: 25px;
                font-size: 1rem;
                font-weight: 500;
                cursor: pointer;
                transition: all 0.3s ease;
                margin: 0 10px;
                text-decoration: none;
                display: inline-block;
            }

            .btn:hover {
                transform: translateY(-2px);
                box-shadow: 0 8px 25px rgba(52, 152, 219, 0.4);
            }

            .btn.secondary {
                background: linear-gradient(45deg, #95a5a6, #7f8c8d);
            }

            @media (max-width: 900px) {
                .nid-card {
                    grid-template-columns: 1fr;
                    gap: 20px;
                }

                .card-info {
                    grid-template-columns: 1fr;
                }

                .address-section {
                    grid-template-columns: 1fr;
                }

                .photo-section {
                    flex-direction: row;
                    justify-content: center;
                }
            }

            @media (max-width: 600px) {
                .upload-container, .data-container {
                    padding: 30px 20px;
                    margin: 10px;
                }

                .header h1 {
                    font-size: 1.8rem;
                }

                .upload-area {
                    padding: 30px 15px;
                }

                .upload-icon {
                    font-size: 3rem;
                }

                .photo-section {
                    flex-direction: column;
                }
            }
        </style>
    </head>
    <body>
        <div class="main-container">
            <!-- Upload Section -->
            <div class="upload-container">
                <div class="header">
                    <h1><i class="fas fa-id-card"></i> NID PDF Extractor</h1>
                    <p>Upload your National ID PDF file to extract data</p>
                    <p style="font-size: 0.85rem; color: #95a5a6;">Supports Bengali & English NID documents</p>
                </div>

                <form id="uploadForm" method="post" enctype="multipart/form-data">
                    <div class="upload-area" id="uploadArea">
                        <i class="fas fa-cloud-upload-alt upload-icon"></i>
                        <div class="upload-text">Click to upload or drag and drop</div>
                        <div class="upload-subtext">PDF files only • Max size: 10MB</div>
                        <input type="file" id="pdfFile" name="pdfFile" accept="application/pdf" required>
                    </div>

                    <div class="file-info" id="fileInfo">
                        <div class="file-name" id="fileName"></div>
                        <div class="file-size" id="fileSize"></div>
                    </div>

                    <button type="submit" name="upload" class="submit-btn" id="submitBtn">
                        <i class="fas fa-magic"></i> Extract Data
                    </button>

                    <div class="loading" id="loading">
                        <div class="spinner"></div>
                        <span>Processing PDF... Please wait</span>
                    </div>
                </form>

                <div class="result" id="result"></div>

                <div class="features">
                    <div class="feature">
                        <i class="fas fa-user"></i>
                        <span>Personal Info</span>
                    </div>
                    <div class="feature">
                        <i class="fas fa-map-marker-alt"></i>
                        <span>Address</span>
                    </div>
                    <div class="feature">
                        <i class="fas fa-camera"></i>
                        <span>Photo & Sign</span>
                    </div>
                </div>
            </div>

            <!-- Data Display Section -->
            <div class="data-container" id="dataContainer">
                <div class="data-header">
                    <h2><i class="fas fa-id-card-alt"></i> Extracted NID Information</h2>
                    <div class="status">
                        <i class="fas fa-check-circle"></i> Successfully Extracted
                    </div>
                </div>

                <div class="nid-card">
                    <div class="card-info">
                        <!-- Personal Information -->
                        <div class="info-group">
                            <h3><i class="fas fa-user"></i> Personal Information</h3>
                            <div class="info-item">
                                <span class="info-label">National ID</span>
                                <span class="info-value" id="display-nid">-</span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">PIN</span>
                                <span class="info-value" id="display-pin">-</span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Voter No</span>
                                <span class="info-value" id="display-voter">-</span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Name (Bangla)</span>
                                <span class="info-value" id="display-name-bn">-</span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Name (English)</span>
                                <span class="info-value" id="display-name-en">-</span>
                            </div>
                        </div>

                        <!-- Birth & Family Information -->
                        <div class="info-group">
                            <h3><i class="fas fa-birthday-cake"></i> Birth & Family</h3>
                            <div class="info-item">
                                <span class="info-label">Date of Birth</span>
                                <span class="info-value" id="display-dob">-</span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Birth Place</span>
                                <span class="info-value" id="display-birth-place">-</span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Father's Name</span>
                                <span class="info-value" id="display-father">-</span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Mother's Name</span>
                                <span class="info-value" id="display-mother">-</span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Spouse Name</span>
                                <span class="info-value" id="display-spouse">-</span>
                            </div>
                        </div>

                        <!-- Additional Information -->
                        <div class="info-group">
                            <h3><i class="fas fa-info-circle"></i> Additional Details</h3>
                            <div class="info-item">
                                <span class="info-label">Gender</span>
                                <span class="info-value" id="display-gender">-</span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Occupation</span>
                                <span class="info-value" id="display-occupation">-</span>
                            </div>
                            <div class="info-item">
                                <span class="info-label">Blood Group</span>
                                <span class="info-value" id="display-blood">-</span>
                            </div>
                        </div>
                    </div>

                    <!-- Photo and Signature Section -->
                    <div class="photo-section">
                        <div class="photo-box">
                            <h4 style="margin-bottom: 15px; color: #2c3e50;"><i class="fas fa-camera"></i> Photo</h4>
                            <div id="photo-display">
                                <div class="photo-placeholder">
                                    <i class="fas fa-user-circle" style="font-size: 3rem; color: #bdc3c7;"></i>
                                    <p>No photo available</p>
                                </div>
                            </div>
                        </div>

                        <div class="signature-box">
                            <h4 style="margin-bottom: 15px; color: #2c3e50;"><i class="fas fa-signature"></i> Signature</h4>
                            <div id="signature-display">
                                <div class="signature-placeholder">
                                    <i class="fas fa-pen-fancy" style="font-size: 2rem; color: #bdc3c7;"></i>
                                    <p>No signature available</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Address Section -->
                <div class="address-section">
                    <div class="address-box">
                        <h4><i class="fas fa-home"></i> Present Address</h4>
                        <div class="address-text" id="display-present-address">-</div>
                    </div>
                    <div class="address-box" style="border-left-color: #27ae60;">
                        <h4><i class="fas fa-map-marker-alt"></i> Permanent Address</h4>
                        <div class="address-text" id="display-permanent-address">-</div>
                    </div>
                </div>

                <!-- Action Buttons -->
                <div class="action-buttons">
                    <button class="btn" onclick="printData()">
                        <i class="fas fa-print"></i> Print
                    </button>
                    <button class="btn secondary" onclick="resetForm()">
                        <i class="fas fa-upload"></i> Upload Another
                    </button>
                </div>
            </div>
        </div>

        <script>
            const uploadArea = document.getElementById('uploadArea');
            const fileInput = document.getElementById('pdfFile');
            const fileInfo = document.getElementById('fileInfo');
            const fileName = document.getElementById('fileName');
            const fileSize = document.getElementById('fileSize');
            const submitBtn = document.getElementById('submitBtn');
            const uploadForm = document.getElementById('uploadForm');
            const loading = document.getElementById('loading');
            const result = document.getElementById('result');
            const dataContainer = document.getElementById('dataContainer');

            // Click to upload
            uploadArea.addEventListener('click', () => {
                fileInput.click();
            });

            // File input change
            fileInput.addEventListener('change', handleFileSelect);

            // Drag and drop
            uploadArea.addEventListener('dragover', (e) => {
                e.preventDefault();
                uploadArea.classList.add('dragover');
            });

            uploadArea.addEventListener('dragleave', () => {
                uploadArea.classList.remove('dragover');
            });

            uploadArea.addEventListener('drop', (e) => {
                e.preventDefault();
                uploadArea.classList.remove('dragover');
                
                const files = e.dataTransfer.files;
                if (files.length > 0 && files[0].type === 'application/pdf') {
                    fileInput.files = files;
                    handleFileSelect();
                } else {
                    showResult('error', 'Please select a valid PDF file.');
                }
            });

            function handleFileSelect() {
                const file = fileInput.files[0];
                if (file) {
                    if (file.type !== 'application/pdf') {
                        showResult('error', 'Please select a valid PDF file.');
                        return;
                    }

                    if (file.size > 10 * 1024 * 1024) { // 10MB limit
                        showResult('error', 'File size must be less than 10MB.');
                        return;
                    }

                    fileName.textContent = file.name;
                    fileSize.textContent = formatFileSize(file.size);
                    fileInfo.classList.add('show');
                    submitBtn.classList.add('show');
                    
                    // Update upload area
                    uploadArea.innerHTML = `
                        <i class="fas fa-file-pdf upload-icon" style="color: #e74c3c;"></i>
                        <div class="upload-text">PDF file selected</div>
                        <div class="upload-subtext">Click to choose a different file</div>
                    `;
                }
            }

            function formatFileSize(bytes) {
                if (bytes === 0) return '0 Bytes';
                const k = 1024;
                const sizes = ['Bytes', 'KB', 'MB', 'GB'];
                const i = Math.floor(Math.log(bytes) / Math.log(k));
                return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
            }

            // Form submission
            uploadForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                
                if (!fileInput.files[0]) {
                    showResult('error', 'Please select a PDF file first.');
                    return;
                }

                submitBtn.style.display = 'none';
                loading.classList.add('show');
                result.classList.remove('show');

                try {
                    const formData = new FormData();
                    formData.append('pdfFile', fileInput.files[0]);
                    formData.append('upload', 'true');
                    formData.append('ajax', 'true');
                    
                    const response = await fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    });

                    const responseText = await response.text();
                    
                    // Check if response is JSON
                    let data;
                    try {
                        data = JSON.parse(responseText);
                    } catch (parseError) {
                        console.error('Response is not JSON:', responseText);
                        showResult('error', 'Server returned invalid response. Please check server configuration.');
                        return;
                    }
                    
                    if (data.status === 'success') {
                        showResult('success', data.message);
                        displayExtractedData(data.data);
                        // Scroll to data section
                        setTimeout(() => {
                            dataContainer.scrollIntoView({ behavior: 'smooth' });
                        }, 500);
                    } else {
                        showResult('error', data.message || 'An error occurred while processing the file.');
                    }
                } catch (error) {
                    console.error('Network error:', error);
                    showResult('error', 'Network error: ' + error.message);
                } finally {
                    loading.classList.remove('show');
                    submitBtn.style.display = 'inline-block';
                }
            });

            function showResult(type, message) {
                result.className = `result ${type} show`;
                result.innerHTML = message;
            }

            function displayExtractedData(data) {
                // Helper function to display value or fallback
                const displayValue = (value, fallback = 'তথ্য পাওয়া যায়নি') => {
                    return value && value.trim() !== '' ? value : fallback;
                };

                // Personal Information
                document.getElementById('display-nid').textContent = displayValue(data.nid);
                document.getElementById('display-pin').textContent = displayValue(data.pin);
                document.getElementById('display-voter').textContent = displayValue(data.voter_no);
                document.getElementById('display-name-bn').textContent = displayValue(data.name_bn);
                document.getElementById('display-name-en').textContent = displayValue(data.name_en);

                // Birth & Family Information
                document.getElementById('display-dob').textContent = displayValue(data.date_of_birth);
                document.getElementById('display-birth-place').textContent = displayValue(data.birth_place);
                document.getElementById('display-father').textContent = displayValue(data.father);
                document.getElementById('display-mother').textContent = displayValue(data.mother);
                document.getElementById('display-spouse').textContent = displayValue(data.spouse);

                // Additional Details
                document.getElementById('display-gender').textContent = displayValue(data.gender);
                document.getElementById('display-occupation').textContent = displayValue(data.occupation);
                document.getElementById('display-blood').textContent = displayValue(data.blood_group);

                // Addresses
                document.getElementById('display-present-address').textContent = displayValue(data.present_address, 'ঠিকানা: তথ্য পাওয়া যায়নি');
                document.getElementById('display-permanent-address').textContent = displayValue(data.permanent_address, 'ঠিকানা: তথ্য পাওয়া যায়নি');

                // Photo
                const photoDisplay = document.getElementById('photo-display');
                if (data.photo) {
                    photoDisplay.innerHTML = `<img src="${data.photo}" alt="NID Photo" onerror="this.parentElement.innerHTML='<div class=\\'photo-placeholder\\'><i class=\\'fas fa-user-circle\\' style=\\'font-size: 3rem; color: #bdc3c7;\\'></i><p>Photo not available</p></div>'">`;
                }

                // Signature
                const signatureDisplay = document.getElementById('signature-display');
                if (data.signature) {
                    signatureDisplay.innerHTML = `<img src="${data.signature}" alt="Signature" onerror="this.parentElement.innerHTML='<div class=\\'signature-placeholder\\'><i class=\\'fas fa-pen-fancy\\' style=\\'font-size: 2rem; color: #bdc3c7;\\'></i><p>Signature not available</p></div>'">`;
                }

                // Show data container
                dataContainer.classList.add('show');
            }

            function printData() {
                // Create a new window for printing
                const printWindow = window.open('', '_blank');
                const dataHtml = document.getElementById('dataContainer').innerHTML;
                
                printWindow.document.write(`
                    <!DOCTYPE html>
                    <html>
                    <head>
                        <title>NID Information</title>
                        <style>
                            body { font-family: Arial, sans-serif; margin: 20px; }
                            .data-container { background: white; }
                            .nid-card { display: grid; grid-template-columns: 1fr 200px; gap: 30px; margin-bottom: 30px; }
                            .card-info { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
                            .info-group { background: #f8f9fa; padding: 20px; border-radius: 10px; border-left: 4px solid #3498db; }
                            .info-group h3 { color: #2c3e50; font-size: 1.1rem; margin-bottom: 15px; }
                            .info-item { margin-bottom: 12px; }
                            .info-label { color: #7f8c8d; font-size: 0.85rem; font-weight: bold; }
                            .info-value { color: #2c3e50; font-size: 1rem; font-weight: 500; }
                            .address-section { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-top: 20px; }
                            .address-box { background: #f8f9fa; padding: 20px; border-radius: 10px; border-left: 4px solid #e74c3c; }
                            .photo-section { display: flex; flex-direction: column; gap: 20px; }
                            .photo-box, .signature-box { background: #f8f9fa; border: 2px dashed #bdc3c7; border-radius: 10px; padding: 20px; text-align: center; }
                            .photo-box img, .signature-box img { max-width: 100%; max-height: 150px; border-radius: 8px; }
                            .action-buttons { display: none; }
                            @media print { 
                                .action-buttons { display: none !important; }
                                body { margin: 0; }
                            }
                        </style>
                    </head>
                    <body>
                        ${dataHtml}
                    </body>
                    </html>
                `);
                
                printWindow.document.close();
                printWindow.focus();
                printWindow.print();
                printWindow.close();
            }

            function resetForm() {
                // Reset form
                uploadForm.reset();
                fileInfo.classList.remove('show');
                submitBtn.classList.remove('show');
                result.classList.remove('show');
                dataContainer.classList.remove('show');
                
                // Reset upload area
                uploadArea.innerHTML = `
                    <i class="fas fa-cloud-upload-alt upload-icon"></i>
                    <div class="upload-text">Click to upload or drag and drop</div>
                    <div class="upload-subtext">PDF files only • Max size: 10MB</div>
                `;
                
                // Scroll back to top
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }
        </script>
    </body>
    </html>
    <?php
}