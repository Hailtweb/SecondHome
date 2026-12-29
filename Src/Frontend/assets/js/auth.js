/**
 * SecondHome - Frontend Authentication & Interactive House Animation (Connected to PHP/MySQL Backend)
 * Dùng chung cho 3 trang tách biệt:
 *   - Src/Frontend/pages/auth/login.html (Đăng nhập không cần OTP; Ghi nhớ phiên đăng nhập trong 5 phút)
 *   - Src/Frontend/pages/auth/register.html (Đăng ký + CAPTCHA + Gửi OTP về Email để kích hoạt)
 *   - Src/Frontend/pages/auth/forgot-password.html (Khôi phục mật khẩu qua Token Email)
 */

document.addEventListener('DOMContentLoaded', () => {
    const AUTH_API_URL = '../../../Backend/api/auth.php';
    const REMEMBER_DURATION_MS = 5 * 60 * 1000; // 5 phút (300.000 ms)

    const body = document.body;
    const houseFigure = document.getElementById('houseFigure');
    const pullCord = document.getElementById('pullCord');
    const cordLine = document.getElementById('cordLine');
    const houseStatusText = document.getElementById('houseStatusText');
    const particlesContainer = document.getElementById('particlesContainer');

    // Âm thanh
    const soundToggle = document.getElementById('soundToggle');
    const soundIcon = document.getElementById('soundIcon');
    let soundEnabled = true;
    let audioCtx = null;

    // Trạng thái đèn căn nhà
    let isHouseLit = false;

    // Phần tử chung trong Auth Card
    const cardTitle = document.getElementById('cardTitle');
    const cardSubtitle = document.getElementById('cardSubtitle');
    const authTabs = document.getElementById('authTabs');
    const authAlert = document.getElementById('authAlert');

    // Các biểu mẫu theo từng trang riêng
    const signinForm = document.getElementById('signinForm');
    const signupForm = document.getElementById('signupForm');
    const otpForm = document.getElementById('otpForm');
    const forgotForm = document.getElementById('forgotForm');
    const resetPasswordForm = document.getElementById('resetPasswordForm');

    // CAPTCHA (trên trang register.html)
    const captchaCanvas = document.getElementById('captchaCanvas');
    const refreshCaptchaBtn = document.getElementById('refreshCaptchaBtn');
    let currentCaptchaCode = '';
    let activeOtpEmail = '';

    /* ==========================================================================
       1. KHỞI TẠO HẠT BỤI ÁNH SÁNG ẤM ÁP (PARTICLES)
       ========================================================================== */
    function initParticles() {
        if (!particlesContainer) return;
        const count = 22;
        particlesContainer.innerHTML = '';
        for (let i = 0; i < count; i++) {
            const p = document.createElement('span');
            p.className = 'warm-particle';
            const size = Math.random() * 6 + 3;
            p.style.width = `${size}px`;
            p.style.height = `${size}px`;
            p.style.left = `${Math.random() * 90 + 5}%`;
            p.style.top = `${Math.random() * 80 + 15}%`;
            p.style.animationDuration = `${Math.random() * 5 + 4}s`;
            p.style.animationDelay = `${Math.random() * 4}s`;
            particlesContainer.appendChild(p);
        }
    }
    initParticles();

    /* ==========================================================================
       2. HIỆU ỨNG ÂM THANH BẬT/TẮT ĐÈN NHÀ (WEB AUDIO API)
       ========================================================================== */
    function playSwitchSound(turningOn) {
        if (!soundEnabled) return;
        try {
            if (!audioCtx) {
                const AudioContextClass = window.AudioContext || window.webkitAudioContext;
                audioCtx = new AudioContextClass();
            }
            if (audioCtx.state === 'suspended') {
                audioCtx.resume();
            }

            const now = audioCtx.currentTime;

            const clickOsc = audioCtx.createOscillator();
            const clickGain = audioCtx.createGain();
            clickOsc.type = 'triangle';
            clickOsc.frequency.setValueAtTime(turningOn ? 520 : 340, now);
            clickOsc.frequency.exponentialRampToValueAtTime(110, now + 0.045);

            clickGain.gain.setValueAtTime(0.18, now);
            clickGain.gain.exponentialRampToValueAtTime(0.001, now + 0.045);

            clickOsc.connect(clickGain);
            clickGain.connect(audioCtx.destination);
            clickOsc.start(now);
            clickOsc.stop(now + 0.05);

            if (turningOn) {
                const hum = audioCtx.createOscillator();
                const humGain = audioCtx.createGain();
                hum.type = 'sine';
                hum.frequency.setValueAtTime(120, now + 0.05);
                humGain.gain.setValueAtTime(0.001, now);
                humGain.gain.linearRampToValueAtTime(0.06, now + 0.08);
                humGain.gain.exponentialRampToValueAtTime(0.001, now + 0.35);

                hum.connect(humGain);
                humGain.connect(audioCtx.destination);
                hum.start(now + 0.05);
                hum.stop(now + 0.38);
            }
        } catch (err) {}
    }

    if (soundToggle) {
        soundToggle.addEventListener('click', () => {
            soundEnabled = !soundEnabled;
            soundIcon.className = soundEnabled ? 'fa-solid fa-volume-high' : 'fa-solid fa-volume-xmark';
            soundToggle.querySelector('span').textContent = soundEnabled ? 'Âm thanh: Bật' : 'Âm thanh: Tắt';
        });
    }

    /* ==========================================================================
       2B. CHUYỂN ĐỔI GIAO DIỆN SÁNG (BAN NGÀY) / TỐI (BAN ĐÊM) ĐỒNG BỘ TOÀN WEB
       ========================================================================== */
    const NIGHT_MODE_KEY = 'secondhome_night_mode';

    function applyAuthDaylightMode(isNight) {
        body.classList.toggle('auth-day-mode', !isNight);
        const btn = document.getElementById('authThemeToggle');
        if (btn) {
            btn.innerHTML = isNight
                ? '<i class="fa-solid fa-moon"></i><span>Giao diện: Tối</span>'
                : '<i class="fa-solid fa-sun"></i><span>Giao diện: Sáng</span>';
            btn.title = isNight
                ? 'Đang ở chế độ Tối — nhấn để chuyển sang Chế độ Sáng (ban ngày)'
                : 'Đang ở chế độ Sáng — nhấn để chuyển sang Chế độ Tối (ban đêm)';
        }
    }

    (function initAuthThemeSwitch() {
        const topBar = document.querySelector('.top-bar');
        if (topBar && soundToggle && !document.getElementById('authThemeToggle')) {
            const actionsWrap = document.createElement('div');
            actionsWrap.className = 'top-bar-actions';

            const themeBtn = document.createElement('button');
            themeBtn.type = 'button';
            themeBtn.id = 'authThemeToggle';
            themeBtn.className = 'theme-toggle-pill';

            soundToggle.parentNode.insertBefore(actionsWrap, soundToggle);
            actionsWrap.appendChild(themeBtn);
            actionsWrap.appendChild(soundToggle);

            themeBtn.addEventListener('click', () => {
                const currentlyNight = !body.classList.contains('auth-day-mode');
                const nextNight = !currentlyNight;
                try {
                    localStorage.setItem(NIGHT_MODE_KEY, nextNight ? '1' : '0');
                } catch (e) {}
                applyAuthDaylightMode(nextNight);
            });
        }

        // Mặc định đồng bộ với chế độ Sáng/Tối toàn hệ thống (mặc định Sáng nếu chưa bật Đêm)
        let isNightPref = false;
        try {
            isNightPref = localStorage.getItem(NIGHT_MODE_KEY) === '1';
        } catch (e) {}
        applyAuthDaylightMode(isNightPref);
    })();

    /* ==========================================================================
       3. LOGIC KÉO DÂY & BẬT / TẮT ĐÈN NGÔI NHÀ SECOND HOME
       ========================================================================== */
    function applyHouseState(lit, withSound = true) {
        isHouseLit = lit;

        if (pullCord) {
            pullCord.classList.add('pulling');
            setTimeout(() => {
                pullCord.classList.remove('pulling');
            }, 240);
        }

        if (withSound) {
            playSwitchSound(isHouseLit);
        }

        if (isHouseLit) {
            body.classList.remove('light-off');
            body.classList.add('light-on');
            if (houseStatusText) {
                houseStatusText.textContent = 'SecondHome đã sáng đèn • Bạn có thể thao tác biểu mẫu bên phải';
            }
            setTimeout(() => {
                const firstInput = document.querySelector('.auth-form.active input');
                if (firstInput) firstInput.focus();
            }, 350);
        } else {
            body.classList.remove('light-on');
            body.classList.add('light-off');
            if (houseStatusText) {
                houseStatusText.textContent = 'Đèn nhà đang tắt • Kéo dây hoặc chạm vào nhà để mở cửa';
            }
            hideAlert();
        }
    }

    function toggleHouseLight() {
        applyHouseState(!isHouseLit, true);
    }

    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('lit') === '1') {
        applyHouseState(true, false);
        if (window.history && window.history.replaceState) {
            window.history.replaceState({}, document.title, window.location.pathname);
        }
    }

    let isDraggingCord = false;
    let startY = 0;

    if (pullCord) {
        pullCord.addEventListener('mousedown', e => {
            e.stopPropagation();
            isDraggingCord = true;
            startY = e.clientY;
        });

        window.addEventListener('mousemove', e => {
            if (!isDraggingCord) return;
            const deltaY = Math.max(0, Math.min(48, e.clientY - startY));
            cordLine.style.height = `${92 + deltaY}px`;
        });

        window.addEventListener('mouseup', () => {
            if (!isDraggingCord) return;
            isDraggingCord = false;
            cordLine.style.height = '';
            toggleHouseLight();
        });
    }

    if (houseFigure) {
        houseFigure.addEventListener('click', e => {
            if (e.target.closest('#pullCord')) return;
            toggleHouseLight();
        });

        houseFigure.addEventListener('keydown', e => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                toggleHouseLight();
            }
        });
    }

    /* ==========================================================================
       4. TIỆN ÍCH THÔNG BÁO & ẨN HIỆN MẬT KHẨU
       ========================================================================== */
    function showAlert(message, type = 'info') {
        if (!authAlert) return;
        const iconMap = {
            success: 'fa-circle-check',
            error: 'fa-circle-exclamation',
            info: 'fa-bell'
        };
        authAlert.className = `auth-alert ${type}`;
        authAlert.innerHTML = `<i class="fa-solid ${iconMap[type] || 'fa-bell'}"></i><span>${message}</span>`;
        authAlert.hidden = false;
    }

    function hideAlert() {
        if (authAlert) authAlert.hidden = true;
    }

    document.querySelectorAll('.toggle-password').forEach(btn => {
        btn.addEventListener('click', () => {
            const targetInput = document.getElementById(btn.dataset.target);
            if (!targetInput) return;
            const icon = btn.querySelector('i');
            if (targetInput.type === 'password') {
                targetInput.type = 'text';
                icon.className = 'fa-regular fa-eye-slash';
            } else {
                targetInput.type = 'password';
                icon.className = 'fa-regular fa-eye';
            }
        });
    });

    /* ==========================================================================
       5. LOGIC TRANG ĐĂNG NHẬP (`login.html` - KHÔNG CẦN OTP, GHI NHỚ PHIÊN 5 PHÚT)
       ========================================================================== */
    if (signinForm) {
        const loginIdentifierInput = document.getElementById('loginIdentifier');
        const loginPasswordInput = document.getElementById('loginPassword');
        const rememberMeCheckbox = document.getElementById('rememberMe');

        // Kiểm tra thông tin đăng nhập đã ghi nhớ trong vòng 5 phút (300 giây)
        try {
            const rawRemember = localStorage.getItem('secondhome_remember_login');
            if (rawRemember) {
                const saved = JSON.parse(rawRemember);
                if (saved && saved.expiresAt && Date.now() < saved.expiresAt) {
                    if (loginIdentifierInput) loginIdentifierInput.value = saved.identifier || '';
                    if (loginPasswordInput) loginPasswordInput.value = saved.password || '';
                    if (rememberMeCheckbox) rememberMeCheckbox.checked = true;
                } else {
                    // Đã quá 5 phút -> Tự động xóa thông tin ghi nhớ
                    localStorage.removeItem('secondhome_remember_login');
                }
            }
        } catch (e) {
            localStorage.removeItem('secondhome_remember_login');
        }

        if (urlParams.get('activated') === '1') {
            const activatedEmail = sessionStorage.getItem('activated_email') || '';
            if (activatedEmail && loginIdentifierInput) {
                loginIdentifierInput.value = activatedEmail;
            }
            showAlert('Kích hoạt tài khoản thành công! Bây giờ bạn có thể đăng nhập.', 'success');
        }

        signinForm.addEventListener('submit', async e => {
            e.preventDefault();
            const identifier = loginIdentifierInput ? loginIdentifierInput.value.trim() : '';
            const password = loginPasswordInput ? loginPasswordInput.value : '';
            const rememberMe = rememberMeCheckbox ? rememberMeCheckbox.checked : true;

            if (!identifier || !password) {
                showAlert('Vui lòng nhập đầy đủ Tên đăng nhập (hoặc Email) và Mật khẩu!', 'error');
                return;
            }

            try {
                const res = await fetch(`${AUTH_API_URL}?action=login`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ identifier, password, rememberMe })
                });

                const data = await res.json();

                if (!res.ok || !data.success) {
                    showAlert(data.message || 'Đăng nhập thất bại. Vui lòng kiểm tra lại thông tin.', 'error');
                    return;
                }

                // Lưu thông tin người dùng (duy trì phiên ổn định 24h - 7 ngày, không tự đăng xuất khi đang thao tác)
                const sessionDurationMs = rememberMe ? (7 * 24 * 60 * 60 * 1000) : (24 * 60 * 60 * 1000);
                const userWithExpiry = {
                    ...data.user,
                    clientExpiresAt: Date.now() + sessionDurationMs
                };
                localStorage.setItem('secondhome_user', JSON.stringify(userWithExpiry));

                // Nếu tích chọn "Ghi nhớ phiên đăng nhập (5 phút)" -> Lưu thông tin trong đúng 5 phút
                if (rememberMe) {
                    localStorage.setItem(
                        'secondhome_remember_login',
                        JSON.stringify({
                            identifier,
                            password,
                            expiresAt: Date.now() + REMEMBER_DURATION_MS
                        })
                    );
                } else {
                    localStorage.removeItem('secondhome_remember_login');
                }

                showAlert(data.message, 'success');

                setTimeout(() => {
                    if (Number(data.user.roleID) === 1) {
                        window.location.href = '../admin/index.html';
                    } else {
                        window.location.href = '../home/index.html';
                    }
                }, 650);
            } catch (err) {
                showAlert(
                    'Không thể kết nối tới máy chủ PHP/MySQL. Hãy chắc chắn bạn đang mở web qua http://localhost/SecondHome và đã bật Apache + MySQL trong XAMPP!',
                    'error'
                );
            }
        });

        /* ==========================================================================
           5B. ĐĂNG NHẬP NHANH BẰNG GOOGLE THẬT (CHUYỂN TỚI accounts.google.com)
           ========================================================================== */
        const googleLoginBtn = document.getElementById('googleLoginBtn');

        if (urlParams.get('gg_error')) {
            const errCode = urlParams.get('gg_error');
            if (errCode === 'account_banned' || errCode === 'account_locked') {
                showAlert('Tài khoản liên kết với Google này đang bị khóa hoặc cấm truy cập.', 'error');
            } else {
                showAlert(`Đăng nhập Google không thành công (${errCode}). Vui lòng kiểm tra lại cấu hình OAuth.`, 'error');
            }
        }

        if (googleLoginBtn) {
            googleLoginBtn.addEventListener('click', async () => {
                try {
                    const res = await fetch(`${AUTH_API_URL}?action=google_redirect&format=json`, {
                        credentials: 'same-origin'
                    });
                    const data = await res.json();
                    if (!res.ok || !data.success) {
                        showAlert(
                            data.message ||
                                'Vui lòng điền GOOGLE_CLIENT_ID và GOOGLE_CLIENT_SECRET trong Src/Backend/config/google_oauth.php',
                            'info'
                        );
                        return;
                    }
                    // Chuyển thẳng trình duyệt sang trang chọn tài khoản thật của Google (accounts.google.com)
                    window.location.href = data.auth_url;
                } catch (err) {
                    showAlert('Không thể kết nối máy chủ PHP để khởi tạo Google OAuth 2.0.', 'error');
                }
            });
        }
    }

    /* ==========================================================================
       6. LOGIC TRANG ĐĂNG KÝ & XÁC THỰC OTP EMAIL (`register.html` -> `api/auth.php`)
       ========================================================================== */
    function generateCaptcha() {
        if (!captchaCanvas) return;
        const ctx = captchaCanvas.getContext('2d');
        const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        currentCaptchaCode = '';
        for (let i = 0; i < 5; i++) {
            currentCaptchaCode += chars.charAt(Math.floor(Math.random() * chars.length));
        }

        ctx.clearRect(0, 0, captchaCanvas.width, captchaCanvas.height);
        ctx.fillStyle = '#181b22';
        ctx.fillRect(0, 0, captchaCanvas.width, captchaCanvas.height);

        for (let i = 0; i < 4; i++) {
            ctx.strokeStyle = `rgba(245, 158, 11, ${Math.random() * 0.35 + 0.15})`;
            ctx.lineWidth = 1.3;
            ctx.beginPath();
            ctx.moveTo(Math.random() * 20, Math.random() * captchaCanvas.height);
            ctx.lineTo(captchaCanvas.width - Math.random() * 20, Math.random() * captchaCanvas.height);
            ctx.stroke();
        }

        ctx.font = 'bold 22px Inter, monospace';
        ctx.textBaseline = 'middle';
        for (let i = 0; i < currentCaptchaCode.length; i++) {
            ctx.save();
            const x = 18 + i * 23;
            const y = captchaCanvas.height / 2 + (Math.random() * 6 - 3);
            const angle = (Math.random() - 0.5) * 0.38;
            ctx.translate(x, y);
            ctx.rotate(angle);
            ctx.fillStyle = i % 2 === 0 ? '#fbbf24' : '#f3f4f6';
            ctx.fillText(currentCaptchaCode[i], 0, 0);
            ctx.restore();
        }
    }

    function switchToOtpStep(targetEmail) {
        if (!signupForm || !otpForm) return;
        activeOtpEmail = targetEmail || '';
        const otpTargetEmail = document.getElementById('otpTargetEmail');
        if (otpTargetEmail) otpTargetEmail.textContent = activeOtpEmail || 'email của bạn';

        signupForm.classList.remove('active');
        otpForm.classList.add('active');
        if (authTabs) authTabs.style.display = 'none';
        if (cardTitle) cardTitle.textContent = 'Verify Email';
        if (cardSubtitle) cardSubtitle.textContent = 'Nhập mã OTP gồm 6 chữ số đã gửi tới Email của bạn';

        const otpDigits = otpForm.querySelectorAll('.otp-digit');
        otpDigits.forEach(input => (input.value = ''));
        if (otpDigits[0]) otpDigits[0].focus();
    }

    function evaluateStrongPassword(pwd) {
        const val = String(pwd || '');
        const rules = [
            { ok: val.length >= 8, label: '≥ 8 ký tự' },
            { ok: /[A-Z]/.test(val), label: 'Chữ in hoa (A-Z)' },
            { ok: /[a-z]/.test(val), label: 'Chữ in thường (a-z)' },
            { ok: /[0-9]/.test(val), label: 'Chữ số (0-9)' },
            { ok: /[^A-Za-z0-9\s]/.test(val), label: 'Ký tự ĐB (!@#$...)' }
        ];
        const score = rules.filter(r => r.ok).length;
        const missing = rules.filter(r => !r.ok).map(r => r.label);
        return {
            valid: score === 5,
            score,
            rules,
            errorMsg: score === 5 ? '' : `Mật khẩu chưa đủ mạnh — cần có: ${missing.join(', ')}.`
        };
    }

    function attachPasswordStrengthMeter(inputId, boxId) {
        const input = document.getElementById(inputId);
        const box = document.getElementById(boxId);
        if (!input || !box) return;

        function renderMeter() {
            const val = input.value || '';
            const res = evaluateStrongPassword(val);
            const colors = ['#ef4444', '#ef4444', '#f59e0b', '#eab308', '#2D99AE', '#22c55e'];
            const labels = ['Nhập mật khẩu', 'Rất yếu', 'Yếu', 'Trung bình', 'Khá mạnh', 'Mật khẩu mạnh'];
            const activeColor = val.length === 0 ? 'rgba(255,255,255,0.16)' : colors[res.score];
            const labelText = val.length === 0 ? labels[0] : labels[res.score];
            const labelColor = val.length === 0 ? '#94a3b8' : colors[res.score];

            const segsHtml = [1, 2, 3, 4, 5]
                .map(i => `<span class="pwd-seg" style="${i <= res.score && val.length > 0 ? `background:${activeColor};` : ''}"></span>`)
                .join('');

            const rulesHtml = res.rules
                .map(
                    r =>
                        `<span class="pwd-rule-item ${r.ok ? 'is-ok' : ''}"><i class="fa-solid ${
                            r.ok ? 'fa-circle-check' : 'fa-circle-dot'
                        }"></i> ${r.label}</span>`
                )
                .join('');

            box.innerHTML = `
                <div class="pwd-strength-bar-row">
                    <div class="pwd-strength-segments">${segsHtml}</div>
                    <span class="pwd-strength-label" style="color:${labelColor};">${labelText}</span>
                </div>
                <div class="pwd-rules-grid">${rulesHtml}</div>
            `;
        }

        renderMeter();
        input.addEventListener('input', renderMeter);
    }

    attachPasswordStrengthMeter('regPassword', 'regPwdStrengthBox');
    attachPasswordStrengthMeter('newResetPassword', 'resetPwdStrengthBox');

    if (signupForm) {
        generateCaptcha();

        if (refreshCaptchaBtn) {
            refreshCaptchaBtn.addEventListener('click', () => {
                generateCaptcha();
                document.getElementById('captchaInput').value = '';
            });
        }

        let isSubmittingSignup = false;
        signupForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (isSubmittingSignup) return;

            const fullName = document.getElementById('regFullName').value.trim();
            const username = document.getElementById('regUsername').value.trim();
            const phone = document.getElementById('regPhone').value.trim();
            const email = document.getElementById('regEmail').value.trim();
            const password = document.getElementById('regPassword').value;
            const captchaVal = document.getElementById('captchaInput').value.trim().toUpperCase();

            if (!fullName || !username || !phone || !email || !password) {
                showAlert('Vui lòng điền đầy đủ thông tin cá nhân bắt buộc.', 'error');
                return;
            }

            const pwdCheck = evaluateStrongPassword(password);
            if (!pwdCheck.valid) {
                showAlert(pwdCheck.errorMsg, 'error');
                return;
            }

            if (captchaVal !== currentCaptchaCode) {
                showAlert('Mã bảo vệ CAPTCHA không chính xác. Vui lòng nhập lại!', 'error');
                generateCaptcha();
                document.getElementById('captchaInput').value = '';
                return;
            }

            const submitBtn = signupForm.querySelector('.primary-submit-btn');
            const originalBtnHtml = submitBtn ? submitBtn.innerHTML : '';
            isSubmittingSignup = true;
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<span>Đang gửi mã OTP tới Gmail...</span><i class="fa-solid fa-spinner fa-spin"></i>';
            }

            try {
                const res = await fetch(`${AUTH_API_URL}?action=register`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ fullName, username, phone, email, password })
                });

                const data = await res.json();
                if (!res.ok || !data.success) {
                    showAlert(data.message || 'Đăng ký không thành công.', 'error');
                    generateCaptcha();
                    return;
                }

                showAlert(data.message, 'success');
                switchToOtpStep(data.email || email);
            } catch (err) {
                showAlert(
                    'Không thể kết nối tới máy chủ PHP/MySQL. Vui lòng mở qua http://localhost/SecondHome và kiểm tra XAMPP!',
                    'error'
                );
            } finally {
                isSubmittingSignup = false;
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalBtnHtml;
                }
            }
        });
    }

    if (otpForm) {
        const otpDigits = otpForm.querySelectorAll('.otp-digit');

        otpDigits.forEach((input, idx) => {
            input.addEventListener('input', e => {
                e.target.value = e.target.value.replace(/[^0-9]/g, '');
                if (e.target.value && idx < otpDigits.length - 1) {
                    otpDigits[idx + 1].focus();
                }
            });

            input.addEventListener('keydown', e => {
                if (e.key === 'Backspace' && !input.value && idx > 0) {
                    otpDigits[idx - 1].focus();
                }
            });

            input.addEventListener('paste', e => {
                e.preventDefault();
                const pasted = (e.clipboardData || window.clipboardData)
                    .getData('text')
                    .replace(/[^0-9]/g, '')
                    .slice(0, 6);
                if (!pasted) return;
                pasted.split('').forEach((ch, i) => {
                    if (otpDigits[i]) otpDigits[i].value = ch;
                });
                const nextFocusIdx = Math.min(pasted.length, otpDigits.length - 1);
                if (otpDigits[nextFocusIdx]) otpDigits[nextFocusIdx].focus();
            });
        });

        const backToSignupBtn = document.getElementById('backToSignupBtn');
        if (backToSignupBtn && signupForm) {
            backToSignupBtn.addEventListener('click', () => {
                hideAlert();
                otpForm.classList.remove('active');
                signupForm.classList.add('active');
                if (authTabs) authTabs.style.display = 'flex';
                if (cardTitle) cardTitle.textContent = 'Create Account';
                if (cardSubtitle) cardSubtitle.textContent = 'Đăng ký tài khoản dành cho người thuê & chủ trọ';
            });
        }

        otpForm.addEventListener('submit', async e => {
            e.preventDefault();
            const enteredOtp = Array.from(otpDigits)
                .map(i => i.value.trim())
                .join('');

            if (enteredOtp.length < 6) {
                showAlert('Vui lòng nhập đủ 6 chữ số OTP.', 'error');
                return;
            }

            try {
                const res = await fetch(`${AUTH_API_URL}?action=verify_otp`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        otpCode: enteredOtp,
                        email: activeOtpEmail
                    })
                });

                const data = await res.json();
                if (!res.ok || !data.success) {
                    showAlert(data.message || 'Mã OTP không chính xác!', 'error');
                    return;
                }

                sessionStorage.setItem('activated_email', data.email || activeOtpEmail);
                showAlert(data.message, 'success');
                setTimeout(() => {
                    window.location.href = 'login.html?lit=1&activated=1';
                }, 700);
            } catch (err) {
                showAlert('Lỗi kết nối máy chủ khi xác thực OTP.', 'error');
            }
        });
    }

    /* ==========================================================================
       7. LOGIC TRANG KHÔI PHỤC MẬT KHẨU KẾT NỐI CSDL (`forgot-password.html`)
       ========================================================================== */
    if (forgotForm) {
        let isSubmittingForgot = false;
        forgotForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (isSubmittingForgot) return;

            const email = document.getElementById('forgotEmail').value.trim();
            if (!email) {
                showAlert('Vui lòng nhập địa chỉ email đã đăng ký tài khoản.', 'error');
                return;
            }

            const submitBtn = forgotForm.querySelector('.primary-submit-btn');
            const originalBtnHtml = submitBtn ? submitBtn.innerHTML : '';
            isSubmittingForgot = true;
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<span>Đang gửi Token tới Gmail...</span><i class="fa-solid fa-spinner fa-spin"></i>';
            }

            try {
                const res = await fetch(`${AUTH_API_URL}?action=forgot_password`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ email })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showAlert(data.message || 'Không tìm thấy email này trong CSDL.', 'error');
                    return;
                }

                showAlert(data.message, 'success');
                if (resetPasswordForm) {
                    forgotForm.classList.remove('active');
                    resetPasswordForm.classList.add('active');
                }
            } catch (err) {
                showAlert('Không thể kết nối máy chủ PHP/MySQL.', 'error');
            } finally {
                isSubmittingForgot = false;
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalBtnHtml;
                }
            }
        });
    }

    if (resetPasswordForm) {
        resetPasswordForm.addEventListener('submit', async e => {
            e.preventDefault();
            const token = document.getElementById('resetTokenInput').value.trim();
            const newPassword = document.getElementById('newResetPassword').value;

            if (!token || !newPassword) {
                showAlert('Vui lòng nhập đầy đủ Mã Token và Mật khẩu mới.', 'error');
                return;
            }

            const resetPwdCheck = evaluateStrongPassword(newPassword);
            if (!resetPwdCheck.valid) {
                showAlert(resetPwdCheck.errorMsg, 'error');
                return;
            }

            try {
                const res = await fetch(`${AUTH_API_URL}?action=reset_password`, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ token, newPassword })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    showAlert(data.message || 'Không thể đặt lại mật khẩu.', 'error');
                    return;
                }

                showAlert(data.message, 'success');
                setTimeout(() => {
                    window.location.href = 'login.html?lit=1';
                }, 900);
            } catch (err) {
                showAlert('Lỗi kết nối máy chủ khi đặt lại mật khẩu.', 'error');
            }
        });
    }
});
