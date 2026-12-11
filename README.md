# EthicLens: ethical, AI-Act-ready proctoring for Moodle

Live human supervision. No AI behaviour analysis. No lockdown browser.

EthicLens adds live proctoring to Moodle quizzes. Students join from the
browser, share their webcam and screen, and pair a phone as a second camera.
A supervisor follows the session in real time.

> **Prelaunch:** EthicLens is in prelaunch. The plugin works immediately after
> installation with 2-minute supervised sessions. Register your organization
> and link the site to unlock 50 free proctoring credits per month, renewed
> automatically. Need more credits for a real exam? Contact support@ethiclens.com
> and we will increase them at no cost. No credit card is required.

## Why EthicLens

- Live human supervision; the supervisor decides.
- Browser-only for students; no lockdown browser or device control.
- Webcam, screen share and a phone as a second camera via QR.
- Up to 30 students per supervisor, with class and focus views.
- Chat and audio keep the supervisor within reach. Students know they are
  supervised throughout the exam, and that human presence—not automated
  surveillance—helps prevent cheating.
- Deterministic signals such as a tab switch or a disconnection, with evidence
  clips only when needed.
- Privacy by design: names are not permanently stored, anonymous mode is
  available, and evidence is deleted within 7 days.
- No biometric identification, no emotion inference and no automated behaviour
  scoring.
- Moodle-native. The institution is the controller; EthicLens is the processor.

## How it works

1. Install the plugin and register or link the Moodle site.
2. Enable EthicLens on a quiz.
3. Students join from the browser and pair their phone.
4. Teachers supervise, chat and review alerts from the EthicLens dashboard.

## Automatic registration

On installation, EthicLens registers the Moodle site automatically. It sends
an opaque site identifier, the site URL/domain and Moodle/plugin versions. When
you link an organisation, the site name is also sent. No student data is sent
until a quiz uses EthicLens.

## Requirements

- Moodle 4.2 or later.
- Students need a laptop or desktop with a webcam and a mobile phone to share
  its camera for 360° views and room tours.
- A modern browser that supports video calls.
- Internet access.

## Installation

Install the plugin ZIP from **Site administration > Plugins > Install plugins**,
or copy it to `mod/quiz/accessrule/ethiclens`, then complete the upgrade
notification.

## Configuration

- Register and link the site from **Site administration > Plugins > Activity
  modules > Quiz > EthicLens**.
- Then edit a quiz, enable EthicLens in the **EthicLens** section, and save the
  quiz.
- Teachers can open the live dashboard from the quiz page.

## Privacy

EthicLens is an external proctoring service. During a proctored quiz it
receives participant identifiers, student names when the quiz is not configured
as anonymous, teacher name and timezone, webcam and screen video, microphone
audio, chat messages, optional selfie/profile photos, proctoring events and
diagnostics.

Names are processed just-in-time and are not permanently stored by EthicLens.
Evidence, chat, alerts and diagnostics are retained for a limited period
(up to 7 days) and then deleted. Moodle's data export does not include the video
evidence, alerts or chat held by EthicLens. To exercise access, portability or
erasure rights over that data, contact your institution (the data controller)
or lopd@ethiclens.com. The current privacy policy is published at
https://api.pro.ethiclens.com/portal/legal/privacidad/ and the data processing
terms (DPA) at https://api.pro.ethiclens.com/portal/legal/encargo-tratamiento/.

## Support

- Email: support@ethiclens.com
- Website: https://ethiclens.com

## License

Copyright (C) 2026 onwards, EthicLens S.L.
Original author: Isaac Marco Blancas <isaac@ethiclens.com>.

This plugin is licensed under the GNU General Public License v3 or later. See
`LICENSE.txt` for the full text.
