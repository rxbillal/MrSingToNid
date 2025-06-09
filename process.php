<?php
// process.php - Separate file for handling PDF processing
require 'vendor/autoload.php';

use Smalot\PdfParser\Parser;

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode([
        "status" => "error",
        "message" => "Only POST method is allowed"
    ]);
    exit;
}

if (!isset($_FILES['pdfFile'])) {
    echo json_encode([
        "status" => "error",
        "message" => "No PDF file uploaded"
    ]);
    exit;
}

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

$uploadDir = __DIR__ . '/uploads/';
$imageDir = $uploadDir . 'images/';

if (!file_exists($uploadDir)) mkdir($uploadDir, 0777, true);
if (!file_exists($imageDir)) mkdir($imageDir, 0777, true);

try {
    // Validate file
    if ($_FILES['pdfFile']['error'] !== UPLOAD_ERR_OK) {
        throw new Exception("File upload error: " . $_FILES['pdfFile']['error']);
    }

    if ($_FILES['pdfFile']['type'] !== 'application/pdf') {
        throw new Exception("Invalid file type. Only PDF files are allowed.");
    }

    if ($_FILES['pdfFile']['size'] > 10 * 1024 * 1024) { // 10MB limit
        throw new Exception("File size too large. Maximum allowed size is 10MB.");
    }

    $tmpName = $_FILES['pdfFile']['tmp_name'];
    $originalName = basename($_FILES['pdfFile']['name']);
    $fileNameOnly = pathinfo($originalName, PATHINFO_FILENAME);
    $uniqueId = uniqid();
    $targetPdf = $uploadDir . $uniqueId . '.pdf';

    if (!move_uploaded_file($tmpName, $targetPdf)) {
        throw new Exception("Failed to move uploaded file.");
    }

    $parser = new Parser();
    $pdf = $parser->parseFile($targetPdf);
    $textContent = $pdf->getText();
    
    // Save extracted text for debugging
    file_put_contents($uploadDir . 'extracted_text_' . $uniqueId . '.txt', $textContent);

    // Extract images
    $uniqueImageDir = $imageDir . $uniqueId . '/';
    mkdir($uniqueImageDir, 0777, true);
    $outputPrefix = $uniqueImageDir . 'image';
    
    // Try to extract images using pdfimages
    exec("pdfimages -j -png \"$targetPdf\" \"$outputPrefix\" 2>&1", $out, $returnCode);
    
    $extractedImages = glob($uniqueImageDir . 'image-*');
    $photoPath = $signPath = null;

    if (count($extractedImages) > 0) {
        $imageSizes = [];
        foreach ($extractedImages as $img) {
            $size = getimagesize($img);
            if ($size !== false) {
                $imageSizes[$img] = $size[0] * $size[1];
            }
        }
        
        if (!empty($imageSizes)) {
            arsort($imageSizes);
            $sortedImages = array_keys($imageSizes);
            
            // Copy largest image as photo
            $photoPath = 'uploads/images/' . $fileNameOnly . '_photo.' . pathinfo($sortedImages[0], PATHINFO_EXTENSION);
            copy($sortedImages[0], $uploadDir . $photoPath);

            // Copy second largest as signature if exists
            if (isset($sortedImages[1])) {
                $signPath = 'uploads/images/' . $fileNameOnly . '_sign.' . pathinfo($sortedImages[1], PATHINFO_EXTENSION);
                copy($sortedImages[1], $uploadDir . $signPath);
            }
        }
    }

    // Extract fields using regex
    $fields = [
        'National ID', 'Pin', 'Voter No', 'Name\\(Bangla\\)', 'Name\\(English\\)', 
        'Date of Birth', 'Birth Place', 'Father Name', 'Mother Name', 'Spouse Name', 
        'Gender', 'Occupation', 'Blood Group'
    ];
    
    $data1 = [];
    foreach ($fields as $field) {
        preg_match("/$field\s*[:\s]*(.*?)(\n|$)/u", $textContent, $matches);
        $data1[trim(str_replace('\\', '', $field))] = trim($matches[1] ?? '');
    }

    // Extract addresses
    preg_match("/Present Address\s*[:\s]*(.*?)(Permanent Address|$)/su", $textContent, $presentAddressMatches);
    preg_match("/Permanent Address\s*[:\s]*(.*?)(Foreign Address|$)/su", $textContent, $permanentAddressMatches);

    $presentAddress = $presentAddressMatches[1] ?? null;
    $permanentAddress = $permanentAddressMatches[1] ?? null;

    $data2 = [
        'Present Address' => formatAddress(cleanAddress($presentAddress)),
        'Permanent Address' => formatAddress(cleanAddress($permanentAddress)),
    ];

    $finalData = array_merge($data1, $data2);
    
    // Fill empty fields with default messages
    foreach ($finalData as $key => $value) {
        if (empty($value)) {
            $finalData[$key] = strpos($key, 'Address') !== false ? "ঠিকানা: তথ্য পাওয়া যায়নি" : "তথ্য পাওয়া যায়নি";
        }
    }

    // Clean up temporary files
    unlink($targetPdf);
    
    // Return success response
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
        "debug" => [
            "images_found" => count($extractedImages),
            "pdfimages_output" => $out,
            "pdfimages_return_code" => $returnCode
        ]
    ]);

} catch (Exception $e) {
    echo json_encode([
        "status" => "error",
        "message" => $e->getMessage(),
        "debug" => [
            "file_error" => $_FILES['pdfFile']['error'] ?? 'unknown',
            "file_size" => $_FILES['pdfFile']['size'] ?? 'unknown',
            "file_type" => $_FILES['pdfFile']['type'] ?? 'unknown'
        ]
    ]);
}
?>