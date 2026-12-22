@echo off
cd /d C:\hpbrain_backend
php artisan schedule:work >> storage\logs\schedule-work.log 2>&1
