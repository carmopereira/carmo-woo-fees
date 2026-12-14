const { execSync } = require('child_process');
const fs = require('fs');
const path = require('path');

// Define paths
const rootDir = path.resolve(__dirname, '..');
const zipName = 'carmo-woo-fees.zip';
const zipPath = path.join(rootDir, zipName);

console.log('🏗️  Building plugin...');

try {
    // Run build first
    execSync('npm run build', { stdio: 'inherit', cwd: rootDir });
    console.log('✅ Build completed successfully!\n');
} catch (error) {
    console.error('❌ Build failed! Cannot create zip file.');
    process.exit(1);
}

console.log('📦 Creating zip file...');

// Remove old zip if it exists
if (fs.existsSync(zipPath)) {
    fs.unlinkSync(zipPath);
    console.log('🗑️  Removed old zip file');
}

// wp-scripts puts the files listed in package.json inside a "carmo-woo-fees" folder,
// so WordPress (and the GitHub updater) always find the plugin in the same place.
try {
    execSync('npm run plugin-zip', { stdio: 'pipe', cwd: rootDir });
    console.log(`✅ Zip file created: ${zipName}`);

    // Get file size
    const stats = fs.statSync(zipPath);
    const fileSizeInKB = (stats.size / 1024).toFixed(2);
    console.log(`📊 File size: ${fileSizeInKB} KB`);
    console.log(`📍 Location: ${zipPath}`);
    console.log('\n🎉 Ready to upload to WordPress!');
} catch (error) {
    console.error('❌ Error creating zip file:', error.message);
    process.exit(1);
}
