<?php
require 'vendor/autoload.php';

use Smalot\PdfParser\Parser;


// Check if form is submitted with a PDF file
if (isset($_POST['upload']) && isset($_FILES['pdfFile'])) {

    // Function to clean address from text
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

    // Function to format address for display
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

    // Set up directories for images
    $uploadDir = 'uploads/';
    $imageDir = $uploadDir . 'images/';
    
    // Create directories if they don't exist
    if (!file_exists($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    if (!file_exists($imageDir)) {
        mkdir($imageDir, 0777, true);
    }

    try {
        // Get the uploaded PDF file
        $file = $_FILES['pdfFile']['tmp_name'];
        $fileName = basename($_FILES['pdfFile']['name'], '.pdf');
        
        // ---- TEXT EXTRACTION ----
        $parser = new Parser();
        $pdf = $parser->parseFile($file);
        $textContent = $pdf->getText();
        file_put_contents($uploadDir . 'extracted_text.txt', $textContent);

        // ---- IMAGE EXTRACTION ----
        // We'll use pdfimages (poppler-utils) to extract images
        // First, save the uploaded file to a known location
        $tempPdfPath = $uploadDir . uniqid() . '.pdf';
        move_uploaded_file($file, $tempPdfPath);
        
        // Create a unique folder for this PDF's images
        $uniqueImageDir = $imageDir . uniqid() . '/';
        if (!file_exists($uniqueImageDir)) {
            mkdir($uniqueImageDir, 0777, true);
        }
        
        // Extract images using pdfimages - a command line tool
        // -j flag preserves JPEG images
        // -png converts non-JPEG images to PNG
        // The output prefix will be followed by a number for each image
        $outputPrefix = $uniqueImageDir . 'image';
        $command = "pdfimages -j -png \"$tempPdfPath\" \"$outputPrefix\"";
        exec($command, $output, $returnCode);
        
        // Check if extraction was successful
        if ($returnCode !== 0) {
            throw new Exception("Image extraction failed. Make sure poppler-utils is installed.");
        }
        
        // Get all extracted images
        $extractedImages = glob($uniqueImageDir . 'image-*');
        
        // Identify photo and signature based on naming convention or other heuristics
        // For this example, we'll assume:
        // - The photo is typically larger in dimensions than the signature
        // - The photo usually comes before the signature in the PDF
        
        $photoPath = null;
        $signPath = null;
        
        if (count($extractedImages) >= 2) {
            // Sort by image number
            usort($extractedImages, function($a, $b) {
                $numA = (int)preg_replace('/.*-(\d+)\..*/', '$1', $a);
                $numB = (int)preg_replace('/.*-(\d+)\..*/', '$1', $b);
                return $numA - $numB;
            });
            
            // Get image sizes to differentiate photo from signature
            $imageSizes = [];
            foreach ($extractedImages as $img) {
                $size = getimagesize($img);
                $imageSizes[$img] = $size[0] * $size[1]; // area in pixels
            }
            
            // Sort by size (descending)
            arsort($imageSizes);
            $sortedImages = array_keys($imageSizes);
            
            // Usually the photo is larger than the signature
            if (count($sortedImages) >= 2) {
                // Copy files to final destinations with proper names
                $photoPath = $imageDir . $fileName . '_photo.' . pathinfo($sortedImages[0], PATHINFO_EXTENSION);
                $signPath = $imageDir . $fileName . '_signature.' . pathinfo($sortedImages[1], PATHINFO_EXTENSION);
                
                copy($sortedImages[0], $photoPath);
                copy($sortedImages[1], $signPath);
            } elseif (count($sortedImages) == 1) {
                // If only one image is found, assume it's the photo
                $photoPath = $imageDir . $fileName . '_photo.' . pathinfo($sortedImages[0], PATHINFO_EXTENSION);
                copy($sortedImages[0], $photoPath);
                $signPath = null;
            }
        }
        
        // Clean up temporary files
        @unlink($tempPdfPath);
        
        // ---- TEXT DATA EXTRACTION ----
        $fields = ['National ID', 'Pin', 'Voter No', 'Name\\(Bangla\\)', 'Name\\(English\\)', 'Date of Birth', 'Birth Place', 'Father Name', 'Mother Name', 'Spouse Name', 'Gender', 'Occupation', 'Blood Group'];
        $data1 = [];
        foreach ($fields as $field) {
            preg_match("/$field\s*[:\s]*(.*?)(\n|$)/u", $textContent, $matches);
            $data1[trim(str_replace('\\', '', $field))] = trim($matches[1] ?? '');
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

        // Final formatted array with photo and signature paths
        $newFormat = [
            'national_id' => $finalData['National ID'],
            'pin' => $finalData['Pin'],
            'voter_no' => $finalData['Voter No'],
            'name' => $finalData['Name(Bangla)'],
            'name_en' => $finalData['Name(English)'],
            'date_of_birth' => $finalData['Date of Birth'],
            'father' => $finalData['Father Name'],
            'mother' => $finalData['Mother Name'],
            'bloodGroup' => $finalData['Blood Group'],
            'gender' => $finalData['Gender'],
            // 'spouse' => $finalData['Spouse Name'],
            'birth_place' => $finalData['Birth Place'],
            'permanent_address' => $finalData['Permanent Address'],
            'present_address' => $finalData['Present Address'],
            'photo' => $photoPath,
            'signature' => $signPath,
        ];

        $success_message = "তথ্য ও ছবি সফলভাবে প্রাপ্ত হয়েছে।";
        
        // Check if this is an API request
        if (isset($_POST['api_request']) || isset($_GET['api']) || 
            (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)) {
            
            // Return JSON response for API use
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'message' => 'Data extracted successfully',
                'data' => $newFormat,
                'timestamp' => date('Y-m-d H:i:s'),
                'file_info' => [
                    'original_name' => $_FILES['pdfFile']['name'],
                    'size' => $_FILES['pdfFile']['size'],
                    'processed_at' => date('c')
                ]
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            exit;
        }
        
    } catch (Exception $e) {
        $error_message = $e->getMessage();
        
        // Check if this is an API request for error response
        if (isset($_POST['api_request']) || isset($_GET['api']) || 
            (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)) {
            
            header('Content-Type: application/json');
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => $error_message,
                'timestamp' => date('Y-m-d H:i:s')
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PDF Data Extractor</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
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

        .container {
            max-width: 1200px;
            margin: 0 auto;
        }

        .header {
            text-align: center;
            color: white;
            margin-bottom: 40px;
        }

        .header h1 {
            font-size: 2.5rem;
            margin-bottom: 10px;
            text-shadow: 0 2px 4px rgba(0,0,0,0.3);
        }

        .header p {
            font-size: 1.1rem;
            opacity: 0.9;
        }

        .upload-section {
            background: white;
            border-radius: 20px;
            padding: 40px;
            box-shadow: 0 20px 40px rgba(0,0,0,0.1);
            margin-bottom: 30px;
            backdrop-filter: blur(10px);
        }

        .upload-area {
            border: 3px dashed #667eea;
            border-radius: 15px;
            padding: 60px 20px;
            text-align: center;
            background: #f8f9ff;
            transition: all 0.3s ease;
            cursor: pointer;
            position: relative;
            overflow: hidden;
        }

        .upload-area:hover {
            border-color: #764ba2;
            background: #f0f2ff;
            transform: translateY(-2px);
        }

        .upload-area.dragover {
            border-color: #4CAF50;
            background: #f0fff4;
        }

        .upload-icon {
            font-size: 4rem;
            color: #667eea;
            margin-bottom: 20px;
            display: block;
        }

        .upload-text {
            font-size: 1.2rem;
            color: #333;
            margin-bottom: 10px;
        }

        .upload-subtext {
            color: #666;
            font-size: 0.9rem;
        }

        .file-input {
            display: none;
        }

        .upload-btn {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border: none;
            padding: 15px 30px;
            border-radius: 50px;
            font-size: 1.1rem;
            cursor: pointer;
            margin-top: 20px;
            transition: all 0.3s ease;
            box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);
        }

        .upload-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(102, 126, 234, 0.6);
        }

        .upload-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }

        .file-info {
            background: #e8f4fd;
            border: 1px solid #b3d9ff;
            border-radius: 10px;
            padding: 15px;
            margin-top: 20px;
            display: none;
        }

        .file-info.show {
            display: block;
        }

        .progress-bar {
            width: 100%;
            height: 6px;
            background: #e0e0e0;
            border-radius: 3px;
            overflow: hidden;
            margin-top: 15px;
            display: none;
        }

        .progress-fill {
            height: 100%;
            background: linear-gradient(90deg, #667eea, #764ba2);
            width: 0%;
            transition: width 0.3s ease;
        }

        .alert {
            padding: 15px 20px;
            border-radius: 10px;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .alert-success {
            background: #d4edda;
            border: 1px solid #c3e6cb;
            color: #155724;
        }

        .alert-error {
            background: #f8d7da;
            border: 1px solid #f5c6cb;
            color: #721c24;
        }

        .result-section {
            background: white;
            border-radius: 20px;
            padding: 30px;
            box-shadow: 0 20px 40px rgba(0,0,0,0.1);
            margin-top: 30px;
        }

        .result-header {
            display: flex;
            justify-content: between;
            align-items: center;
            margin-bottom: 20px;
            flex-wrap: wrap;
            gap: 15px;
        }

        .result-title {
            font-size: 1.5rem;
            color: #333;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .copy-btn {
            background: #28a745;
            color: white;
            border: none;
            padding: 10px 20px;
            border-radius: 25px;
            cursor: pointer;
            font-size: 0.9rem;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .copy-btn:hover {
            background: #218838;
            transform: translateY(-1px);
        }

        .json-container {
            background: #1e1e1e;
            border-radius: 10px;
            padding: 20px;
            overflow-x: auto;
            max-height: 600px;
            position: relative;
        }

        .json-content {
            color: #f8f8f2;
            font-family: 'Courier New', monospace;
            font-size: 14px;
            line-height: 1.5;
            white-space: pre-wrap;
        }

        .json-key {
            color: #66d9ef;
        }

        .json-string {
            color: #a6e22e;
        }

        .json-number {
            color: #ae81ff;
        }

        .json-null {
            color: #f92672;
        }

        .loading {
            display: none;
            text-align: center;
            padding: 40px;
        }

        .loading.show {
            display: block;
        }

        .spinner {
            width: 50px;
            height: 50px;
            border: 5px solid #f3f3f3;
            border-top: 5px solid #667eea;
            border-radius: 50%;
            animation: spin 1s linear infinite;
            margin: 0 auto 20px;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }

        .images-section {
            margin-top: 30px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
        }

        .image-card {
            background: white;
            border: 2px solid #e9ecef;
            border-radius: 10px;
            padding: 20px;
            text-align: center;
            transition: all 0.3s ease;
        }

        .image-card:hover {
            border-color: #667eea;
            box-shadow: 0 8px 25px rgba(102, 126, 234, 0.15);
        }

        .image-card img {
            max-width: 100%;
            max-height: 250px;
            border: 1px solid #dee2e6;
            /* Preserve original image background - no background color applied */
            image-rendering: -webkit-optimize-contrast;
            image-rendering: optimize-contrast;
            object-fit: contain;
        }

        .signature-img {
            /* Special styling for signature images */
            background: transparent !important;
            border: 1px dashed #ccc;
            padding: 10px;
        }

        .image-title {
            font-weight: bold;
            color: #333;
            margin-bottom: 10px;
        }

        @media (max-width: 768px) {
            .container {
                padding: 10px;
            }
            
            .upload-section {
                padding: 20px;
            }
            
            .header h1 {
                font-size: 2rem;
            }
            
            .result-header {
                flex-direction: column;
                align-items: flex-start;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1><i class="fas fa-file-pdf"></i> PDF Data Extractor</h1>
            <p>Upload your PDF file to extract data and images</p>
        </div>

        <?php if (isset($success_message)): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                <?php echo $success_message; ?>
            </div>
        <?php endif; ?>

        <?php if (isset($error_message)): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-triangle"></i>
                <?php echo $error_message; ?>
            </div>
        <?php endif; ?>

        <div class="upload-section">
            <form method="POST" enctype="multipart/form-data" id="uploadForm">
                <div class="upload-area" id="uploadArea">
                    <i class="fas fa-cloud-upload-alt upload-icon"></i>
                    <div class="upload-text">Click to upload or drag and drop</div>
                    <div class="upload-subtext">PDF files only (Max size: 10MB)</div>
                    <input type="file" name="pdfFile" accept=".pdf" class="file-input" id="fileInput" required>
                </div>
                
                <div class="file-info" id="fileInfo">
                    <div id="fileName"></div>
                    <div id="fileSize"></div>
                </div>
                
                <div class="progress-bar" id="progressBar">
                    <div class="progress-fill" id="progressFill"></div>
                </div>
                
                <div style="text-align: center;">
                    <button type="submit" name="upload" class="upload-btn" id="uploadBtn">
                        <i class="fas fa-upload"></i> Extract Data
                    </button>
                    
                    <div style="margin-top: 15px;">
                        <label style="display: flex; align-items: center; justify-content: center; gap: 8px; color: #666; font-size: 0.9rem;">
                            <input type="checkbox" name="api_request" id="apiRequest" style="transform: scale(1.2);">
                            Return JSON response for API use
                        </label>
                    </div>
                </div>
            </form>
        </div>

        <div class="loading" id="loading">
            <div class="spinner"></div>
            <div>Processing your PDF file...</div>
        </div>

        <?php if (isset($newFormat)): ?>
            <div class="result-section">
                <div class="result-header">
                    <div class="result-title">
                        <i class="fas fa-code"></i>
                        Extracted Data (JSON Format)
                    </div>
                    <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                        <button class="copy-btn" onclick="copyJSON()">
                            <i class="fas fa-copy"></i>
                            Copy JSON
                        </button>
                        <button class="copy-btn" onclick="downloadJSON()" style="background: #17a2b8;">
                            <i class="fas fa-download"></i>
                            Download JSON
                        </button>
                        <button class="copy-btn" onclick="showAPIInfo()" style="background: #6f42c1;">
                            <i class="fas fa-api"></i>
                            API Info
                        </button>
                    </div>
                </div>
                
                <div class="json-container">
                    <div class="json-content" id="jsonContent"><?php echo formatJSON(json_encode($newFormat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); ?></div>
                </div>

                <?php if ($newFormat['photo'] || $newFormat['signature']): ?>
                    <div class="images-section">
                        <?php if ($newFormat['photo'] && file_exists($newFormat['photo'])): ?>
                            <div class="image-card">
                                <div class="image-title"><i class="fas fa-user"></i> Photo</div>
                                <img src="<?php echo $newFormat['photo']; ?>" alt="Extracted Photo">
                                <div style="margin-top: 10px; font-size: 0.9rem; color: #666;">
                                    Original image preserved
                                </div>
                            </div>
                        <?php endif; ?>
                        
                        <?php if ($newFormat['signature'] && file_exists($newFormat['signature'])): ?>
                            <div class="image-card">
                                <div class="image-title"><i class="fas fa-signature"></i> Signature</div>
                                <img src="<?php echo $newFormat['signature']; ?>" alt="Extracted Signature" class="signature-img">
                                <div style="margin-top: 10px; font-size: 0.9rem; color: #666;">
                                    Original signature preserved
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <script>
        // File upload handling
        const uploadArea = document.getElementById('uploadArea');
        const fileInput = document.getElementById('fileInput');
        const fileInfo = document.getElementById('fileInfo');
        const fileName = document.getElementById('fileName');
        const fileSize = document.getElementById('fileSize');
        const uploadForm = document.getElementById('uploadForm');
        const loading = document.getElementById('loading');

        // Click to upload
        uploadArea.addEventListener('click', () => {
            fileInput.click();
        });

        // Drag and drop functionality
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
                handleFileSelect(files[0]);
            }
        });

        // File input change
        fileInput.addEventListener('change', (e) => {
            if (e.target.files.length > 0) {
                handleFileSelect(e.target.files[0]);
            }
        });

        function handleFileSelect(file) {
            fileName.textContent = `File: ${file.name}`;
            fileSize.textContent = `Size: ${(file.size / 1024 / 1024).toFixed(2)} MB`;
            fileInfo.classList.add('show');
        }

        // Form submission
        uploadForm.addEventListener('submit', () => {
            loading.classList.add('show');
        });

        // Copy JSON function
        function copyJSON() {
            const jsonContent = document.getElementById('jsonContent').textContent;
            navigator.clipboard.writeText(jsonContent).then(() => {
                const copyBtn = document.querySelector('.copy-btn');
                const originalText = copyBtn.innerHTML;
                copyBtn.innerHTML = '<i class="fas fa-check"></i> Copied!';
                copyBtn.style.background = '#28a745';
                
                setTimeout(() => {
                    copyBtn.innerHTML = originalText;
                    copyBtn.style.background = '#28a745';
                }, 2000);
            });
        }

        // Download JSON function
        function downloadJSON() {
            const jsonContent = document.getElementById('jsonContent').textContent;
            const blob = new Blob([jsonContent], { type: 'application/json' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'extracted_data_' + new Date().toISOString().slice(0, 19).replace(/:/g, '-') + '.json';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        }

        // Show API information
        function showAPIInfo() {
            const modal = document.createElement('div');
            modal.style.cssText = `
                position: fixed;
                top: 0;
                left: 0;
                width: 100%;
                height: 100%;
                background: rgba(0,0,0,0.5);
                display: flex;
                justify-content: center;
                align-items: center;
                z-index: 1000;
            `;
            
            const content = document.createElement('div');
            content.style.cssText = `
                background: white;
                padding: 30px;
                border-radius: 15px;
                max-width: 600px;
                width: 90%;
                max-height: 80vh;
                overflow-y: auto;
                position: relative;
            `;
            
            content.innerHTML = `
                <div style="display: flex; justify-content: between; align-items: center; margin-bottom: 20px;">
                    <h2 style="margin: 0; color: #333;"><i class="fas fa-api"></i> API Usage Guide</h2>
                    <button onclick="this.closest('.modal').remove()" style="background: #dc3545; color: white; border: none; padding: 8px 12px; border-radius: 5px; cursor: pointer;">×</button>
                </div>
                
                <div style="margin-bottom: 20px;">
                    <h3 style="color: #667eea;">Method 1: Using Checkbox</h3>
                    <p>Check the "Return JSON response for API use" checkbox before uploading to get pure JSON response.</p>
                </div>
                
                <div style="margin-bottom: 20px;">
                    <h3 style="color: #667eea;">Method 2: Add API Parameter</h3>
                    <p>Add <code>?api=1</code> to your URL or send <code>api_request=1</code> in POST data.</p>
                    <code style="background: #f8f9fa; padding: 10px; display: block; border-radius: 5px; margin-top: 10px;">
                        POST ${window.location.href}?api=1
                    </code>
                </div>
                
                <div style="margin-bottom: 20px;">
                    <h3 style="color: #667eea;">Method 3: Send Accept Header</h3>
                    <p>Send HTTP Accept header as <code>application/json</code></p>
                    <code style="background: #f8f9fa; padding: 10px; display: block; border-radius: 5px; margin-top: 10px;">
                        Accept: application/json
                    </code>
                </div>
                
                <div style="margin-bottom: 20px;">
                    <h3 style="color: #667eea;">Sample cURL Command</h3>
                    <code style="background: #1e1e1e; color: #f8f8f2; padding: 15px; display: block; border-radius: 5px; font-size: 12px; line-height: 1.4;">
curl -X POST "${window.location.href}?api=1" \\
  -H "Accept: application/json" \\
  -F "pdfFile=@/path/to/your/file.pdf" \\
  -F "upload=1"
                    </code>
                </div>
                
                <div style="margin-bottom: 20px;">
                    <h3 style="color: #667eea;">Response Format</h3>
                    <p><strong>Success Response:</strong></p>
                    <code style="background: #f8f9fa; padding: 10px; display: block; border-radius: 5px; font-size: 12px;">
{
  "success": true,
  "message": "Data extracted successfully",
  "data": { /* extracted data */ },
  "timestamp": "2024-01-01 12:00:00",
  "file_info": { /* file information */ }
}
                    </code>
                    
                    <p style="margin-top: 15px;"><strong>Error Response:</strong></p>
                    <code style="background: #f8f9fa; padding: 10px; display: block; border-radius: 5px; font-size: 12px;">
{
  "success": false,
  "error": "Error message",
  "timestamp": "2024-01-01 12:00:00"
}
                    </code>
                </div>
            `;
            
            modal.className = 'modal';
            modal.appendChild(content);
            document.body.appendChild(modal);
            
            modal.addEventListener('click', (e) => {
                if (e.target === modal) {
                    modal.remove();
                }
            });
        }
    </script>
</body>
</html>

<?php
function formatJSON($json) {
    // Simple JSON syntax highlighting
    $json = htmlspecialchars($json);
    
    // Highlight keys
    $json = preg_replace('/"([^"]+)":/', '<span class="json-key">"$1":</span>', $json);
    
    // Highlight strings
    $json = preg_replace('/:\s*"([^"]*)"/', ': <span class="json-string">"$1"</span>', $json);
    
    // Highlight null values
    $json = preg_replace('/:\s*null/', ': <span class="json-null">null</span>', $json);
    
    return $json;
}
?>