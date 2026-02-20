<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(Request $request)
    {
        $user = $request->user();
        
        $request->validate([
            'firstName' => 'nullable|string|max:255',
            'lastName' => 'nullable|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . $user->employeeNum . ',employeeNum',
            'dob' => 'nullable|date',
            'sex' => 'nullable|in:Male,Female',
            'profile_picture' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048'
        ]);

        $updateData = [];
        
        if ($request->firstName) $updateData['firstName'] = $request->firstName;
        if ($request->lastName) $updateData['lastName'] = $request->lastName;

        // Keep the canonical display name in sync with first/last name edits.
        if ($request->filled('firstName') || $request->filled('lastName')) {
            $firstName = $request->filled('firstName') ? $request->input('firstName') : $user->firstName;
            $lastName = $request->filled('lastName') ? $request->input('lastName') : $user->lastName;
            $composed = trim(preg_replace('/\s+/', ' ', trim((string) ($firstName ?? '') . ' ' . (string) ($lastName ?? ''))));
            if ($composed !== '') {
                $updateData['name'] = $composed;
            }
        }
        $updateData['email'] = $request->email;
        
        if ($request->dob) {
            $updateData['dob'] = $request->dob;
            // Calculate age from date of birth
            $dob = new \DateTime($request->dob);
            $today = new \DateTime();
            $age = $today->diff($dob)->y;
            // Only update age if it's a valid value (greater than 0)
            if ($age > 0 && $age <= 120) {
                $updateData['age'] = $age;
            }
        }
        
        if ($request->sex) $updateData['sex'] = $request->sex;

        if ($request->hasFile('profile_picture')) {
            $file = $request->file('profile_picture');

            if (!$file->isValid()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Upload failed: invalid file upload (check PHP upload limits).'
                ], 422);
            }

            // Determine the correct uploads directory
            $uploadsDir = public_path('uploads');
            
            // On shared hosting (x10hosting), check if public_html exists as a sibling to Laravel root
            try {
                $publicHtmlPath = realpath(base_path('../public_html/uploads'));
                if ($publicHtmlPath && is_dir($publicHtmlPath) && is_writable($publicHtmlPath)) {
                    $uploadsDir = $publicHtmlPath;
                    \Log::info('Using public_html uploads for shared hosting', ['path' => $uploadsDir]);
                }
            } catch (\Throwable $e) {
                // Silently fall back to default public_path if detection fails
                \Log::debug('Public_html detection failed, using default path', ['error' => $e->getMessage()]);
            }
            
            try {
                if (!File::exists($uploadsDir)) {
                    File::makeDirectory($uploadsDir, 0775, true);
                }
            } catch (\Throwable $e) {
                \Log::error('Failed to create uploads dir: ' . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'message' => 'Upload failed: server cannot create the uploads folder.'
                ], 500);
            }

            if (!is_dir($uploadsDir) || !is_writable($uploadsDir)) {
                \Log::error('Uploads dir not writable', ['dir' => $uploadsDir]);
                return response()->json([
                    'success' => false,
                    'message' => 'Upload failed: uploads folder is not writable on the server.'
                ], 500);
            }

            $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
            $filename = (string) Str::uuid() . '.' . $ext;
            $savedPath = $uploadsDir . '/' . $filename;

            \Log::info('Attempting profile picture upload', [
                'original_name' => $file->getClientOriginalName(),
                'target_filename' => $filename,
                'target_path' => $savedPath,
                'uploads_dir' => $uploadsDir
            ]);

            try {
                $moved = $file->move($uploadsDir, $filename);
                
                if (!$moved) {
                    throw new \Exception('File move returned false');
                }
                
                \Log::info('File move() completed', ['moved' => get_class($moved)]);
            } catch (\Throwable $e) {
                \Log::error('Profile picture move failed', [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString()
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Upload failed while saving the file: ' . $e->getMessage()
                ], 500);
            }

            // Verify the file was actually saved
            if (!file_exists($savedPath)) {
                \Log::error('Profile picture was moved but does not exist', [
                    'path' => $savedPath,
                    'uploads_dir' => $uploadsDir,
                    'filename' => $filename,
                    'dir_exists' => file_exists($uploadsDir),
                    'dir_writable' => is_writable($uploadsDir)
                ]);
                return response()->json([
                    'success' => false,
                    'message' => 'Upload failed: file was not saved to disk (check server permissions).'
                ], 500);
            }

            $actualSize = filesize($savedPath);
            if ($actualSize === false || $actualSize === 0) {
                \Log::error('Profile picture saved but has invalid size', [
                    'path' => $savedPath,
                    'size' => $actualSize
                ]);
                @unlink($savedPath); // Clean up invalid file
                return response()->json([
                    'success' => false,
                    'message' => 'Upload failed: file saved but appears to be empty or corrupted.'
                ], 500);
            }

            \Log::info('Profile picture uploaded successfully', [
                'filename' => $filename,
                'size' => $actualSize,
                'path' => $savedPath
            ]);

            $updateData['profile_picture'] = $filename;
        }

        if (isset($updateData['email']) && $updateData['email'] !== $user->email) {
            $updateData['email_verified_at'] = null;
        }

        // Use DB update to bypass any model events that might interfere
        \DB::table('users')
            ->where('employeeNum', $user->employeeNum)
            ->update($updateData);

        $response = [
            'success' => true,
            'message' => 'Profile updated successfully'
        ];

        // If profile picture was updated, return the URL
        if (isset($updateData['profile_picture'])) {
            $response['profile_picture'] = $updateData['profile_picture'];
            $response['profile_picture_url'] = asset('uploads/' . $updateData['profile_picture']);
        }

        return response()->json($response);
    }

    /**
     * Update the user's about section.
     */
    public function updateAbout(Request $request)
    {
        $user = $request->user();
        
        $request->validate([
            'about' => 'nullable|string|max:1000'
        ]);

        $user->about = $request->about;
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'About section updated successfully'
        ]);
    }

    /**
     * Update the user's password.
     */
    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|current_password',
            'new_password' => 'required|min:8|confirmed'
        ]);

        $user = $request->user();
        $user->password = bcrypt($request->new_password);
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Password changed successfully'
        ]);
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
