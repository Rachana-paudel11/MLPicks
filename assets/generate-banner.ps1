Add-Type -AssemblyName System.Drawing

function Create-RoundedRectPath($rect, $radius) {
    $path = New-Object System.Drawing.Drawing2D.GraphicsPath
    $diameter = $radius * 2
    $arc = New-Object System.Drawing.RectangleF $rect.X, $rect.Y, $diameter, $diameter

    $path.AddArc($arc, 180, 90)
    $arc.X = $rect.Right - $diameter
    $path.AddArc($arc, 270, 90)
    $arc.Y = $rect.Bottom - $diameter
    $path.AddArc($arc, 0, 90)
    $arc.X = $rect.Left
    $path.AddArc($arc, 90, 90)
    $path.CloseFigure()
    return $path
}

function Draw-CoverImage($gfx, $image, $targetRect, $radius) {
    $srcW = $image.Width
    $srcH = $image.Height
    $targetAspect = $targetRect.Width / $targetRect.Height
    $srcAspect = $srcW / $srcH

    if ($srcAspect -gt $targetAspect) {
        $cropH = $srcH
        $cropW = [int]($srcH * $targetAspect)
        $cropX = [int](($srcW - $cropW) / 2)
        $cropY = 0
    } else {
        $cropW = $srcW
        $cropH = [int]($srcW / $targetAspect)
        $cropX = 0
        $cropY = [int](($srcH - $cropH) / 2)
    }

    $srcRect = New-Object System.Drawing.Rectangle $cropX, $cropY, $cropW, $cropH
    $path = Create-RoundedRectPath $targetRect $radius
    $oldClip = $gfx.Clip
    $gfx.SetClip($path)
    $gfx.DrawImage($image, $targetRect, $srcRect, [System.Drawing.GraphicsUnit]::Pixel)
    $gfx.Clip = $oldClip
}

$width = 1544
$height = 500
$bmp = New-Object System.Drawing.Bitmap $width, $height, ([System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
$g = [System.Drawing.Graphics]::FromImage($bmp)

$g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
$g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
$g.PixelOffsetMode = [System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
$g.TextRenderingHint = [System.Drawing.Text.TextRenderingHint]::ClearTypeGridFit

# 1. Clean Canvas Background
$g.Clear([System.Drawing.Color]::White)

# 2. Ambient Atmosphere Glows
$glow1 = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(14, 99, 102, 241))
$g.FillEllipse($glow1, -60, -40, 520, 420)
$glow2 = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(12, 14, 165, 233))
$g.FillEllipse($glow2, 1060, 140, 520, 380)

# 3. Fine Dot Grid Texture
$dotBrush = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(55, 148, 163, 184))
for ($x = 24; $x -lt $width; $x += 28) {
    for ($y = 24; $y -lt $height; $y += 28) {
        $g.FillEllipse($dotBrush, $x, $y, 2.0, 2.0)
    }
}

# Typography Definitions
$fontName = "Segoe UI"
$fBold = [System.Drawing.FontStyle]::Bold
$fReg = [System.Drawing.FontStyle]::Regular

$fLogo = New-Object System.Drawing.Font $fontName, ([float]26.0), $fBold
$fBadge = New-Object System.Drawing.Font $fontName, ([float]8.5), $fBold
$fHeadline = New-Object System.Drawing.Font $fontName, ([float]29.0), $fBold
$fSub = New-Object System.Drawing.Font $fontName, ([float]12.0), $fReg
$fPillBold = New-Object System.Drawing.Font $fontName, ([float]10.0), $fBold
$fPillReg = New-Object System.Drawing.Font $fontName, ([float]10.0), $fReg

# Right Section Typography (Section Headings)
$fSectionHeading = New-Object System.Drawing.Font $fontName, ([float]16.0), $fBold
$fCardTitleGrid = New-Object System.Drawing.Font $fontName, ([float]9.5), $fBold
$fCardTitleList = New-Object System.Drawing.Font $fontName, ([float]11.0), $fBold
$fCardDate = New-Object System.Drawing.Font $fontName, ([float]8.5), $fReg
$fMicro = New-Object System.Drawing.Font $fontName, ([float]8.0), $fBold
$fNavIndicator = New-Object System.Drawing.Font $fontName, ([float]9.0), $fBold

# Color Palette
$cDark = [System.Drawing.Color]::FromArgb(255, 15, 23, 42)
$cIndigo = [System.Drawing.Color]::FromArgb(255, 79, 70, 229)
$cBlue = [System.Drawing.Color]::FromArgb(255, 37, 99, 235)
$cMuted = [System.Drawing.Color]::FromArgb(255, 71, 85, 105)
$cDate = [System.Drawing.Color]::FromArgb(255, 156, 163, 175)
$cBorder = [System.Drawing.Color]::FromArgb(255, 226, 232, 240)
$cCardBorder = [System.Drawing.Color]::FromArgb(255, 229, 231, 235)

$bDark = New-Object System.Drawing.SolidBrush $cDark
$bIndigo = New-Object System.Drawing.SolidBrush $cIndigo
$bMuted = New-Object System.Drawing.SolidBrush $cMuted
$bDate = New-Object System.Drawing.SolidBrush $cDate
$bWhite = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::White)
$pBorder = New-Object System.Drawing.Pen $cBorder, 1.2
$pCardBorder = New-Object System.Drawing.Pen $cCardBorder, 1.0

# String Formatters
$sfGeneric = [System.Drawing.StringFormat]::GenericTypographic
$sfCenter = New-Object System.Drawing.StringFormat
$sfCenter.Alignment = [System.Drawing.StringAlignment]::Center
$sfCenter.LineAlignment = [System.Drawing.StringAlignment]::Center
$sfRight = New-Object System.Drawing.StringFormat
$sfRight.Alignment = [System.Drawing.StringAlignment]::Far
$sfRight.LineAlignment = [System.Drawing.StringAlignment]::Center

# ==========================================================
# LEFT BRAND SECTION: ICON & TITLE
# ==========================================================
$iconPaths = @(
    "D:\laragon\www\wordpress07\wp-content\plugins\mlpicks\assets\icon-256x256.png",
    "C:\Users\GENUINE COMPUTER\.gemini\antigravity\brain\3cce3b15-f741-4f48-8279-af103314702d\icon-256x256.png",
    "D:\mlpicks-svn\assets\icon-256x256.png",
    "C:\Users\GENUINE COMPUTER\.gemini\antigravity\brain\3cce3b15-f741-4f48-8279-af103314702d\.user_uploaded\media_1794933685314_e2c50793.png"
)
$resolvedIconPath = $null
foreach ($p in $iconPaths) {
    if (Test-Path $p) {
        $resolvedIconPath = $p
        break
    }
}

if ($resolvedIconPath) {
    $realIcon = [System.Drawing.Image]::FromFile($resolvedIconPath)
    
    # Soft ambient glow shadow under the icon
    for ($i = 8; $i -ge 2; $i -= 2) {
        $shRect = New-Object System.Drawing.RectangleF (72 - $i/2), (58 + $i), (54 + $i), 54
        $shPath = Create-RoundedRectPath $shRect 16
        $g.FillPath((New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb([int](24/$i), 79, 70, 229))), $shPath)
    }

    # Draw rounded clipped 3D icon
    $clipRect = New-Object System.Drawing.RectangleF 72, 56, 54, 54
    $iconClipPath = Create-RoundedRectPath $clipRect 16
    $oldClip = $g.Clip
    $g.SetClip($iconClipPath)
    $g.DrawImage($realIcon, 72, 56, 54, 54)
    $g.Clip = $oldClip
    $realIcon.Dispose()
    Write-Output "Drew official 3D icon from $resolvedIconPath"
} else {
    Write-Error "CRITICAL: Icon file not found in any path!"
}

# MLPicks Title (X = 138, Y = 62)
$g.DrawString("ML", $fLogo, $bDark, 138, 62)
$mlW = $g.MeasureString("ML", $fLogo).Width
$g.DrawString("Picks", $fLogo, $bIndigo, (138 + $mlW - 6), 62)

# Top Badge: ML-POWERED RECOMMENDATIONS
$badgeRect = New-Object System.Drawing.RectangleF 302, 68, 220, 30
$badgePath = Create-RoundedRectPath $badgeRect 15
$g.FillPath((New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(255, 238, 242, 255))), $badgePath)
$g.DrawPath((New-Object System.Drawing.Pen ([System.Drawing.Color]::FromArgb(255, 199, 210, 254)), 1), $badgePath)
$g.DrawString("ML-POWERED RECOMMENDATIONS", $fBadge, $bIndigo, (New-Object System.Drawing.RectangleF 302, 69, 220, 28), $sfCenter)

# Hero Headline: Personalised & Automated
$g.DrawString("Personalised & Automated", $fHeadline, $bDark, 72, 138)

# Line 2 with Gradient for "Related Posts" + "for WordPress"
$ptText1 = New-Object System.Drawing.PointF 72, 188
$ptText2 = New-Object System.Drawing.PointF 340, 188
$textGrad = New-Object System.Drawing.Drawing2D.LinearGradientBrush -ArgumentList $ptText1, $ptText2, $cIndigo, $cBlue
$g.DrawString("Related Posts", $fHeadline, $textGrad, 72, 188)
$rpW = $g.MeasureString("Related Posts", $fHeadline).Width
$g.DrawString("for WordPress", $fHeadline, $bDark, (72 + $rpW - 6), 188)

# Subtitle
$subLine1 = "Keep visitors on your website longer with tailored content suggestions."
$subLine2 = "Quiet background matching delivers instant results with zero page delay."
$subText = $subLine1 + [Environment]::NewLine + $subLine2
$g.DrawString($subText, $fSub, $bMuted, 72, 252)

# ==========================================================
# BOTTOM FEATURE PILLS: PRECISION ALIGNED
# ==========================================================
function Draw-FeaturePill($gfx, $x, $y, $w, $h, $iconColor, $title, $sub) {
    $shadowRect = New-Object System.Drawing.RectangleF $x, ($y + 2), $w, $h
    $shadowPath = Create-RoundedRectPath $shadowRect ($h / 2)
    $gfx.FillPath((New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(12, 15, 23, 42))), $shadowPath)
    
    $rect = New-Object System.Drawing.RectangleF $x, $y, $w, $h
    $path = Create-RoundedRectPath $rect ($h / 2)
    $gfx.FillPath($bWhite, $path)
    $gfx.DrawPath($pBorder, $path)

    $dotSize = 10.0
    $dotY = $y + (($h - $dotSize) / 2.0)
    $dotX = $x + 16.0
    $gfx.FillEllipse((New-Object System.Drawing.SolidBrush $iconColor), $dotX, $dotY, $dotSize, $dotSize)

    $textX = $dotX + $dotSize + 10.0
    $textY = $y + 13.5
    
    $gfx.DrawString($title, $fPillBold, $bDark, (New-Object System.Drawing.PointF $textX, $textY), $sfGeneric)
    $tWidth = $gfx.MeasureString($title, $fPillBold, [System.Drawing.PointF]::Empty, $sfGeneric).Width
    
    $subX = $textX + $tWidth + 5.0
    $gfx.DrawString($sub, $fPillReg, $bMuted, (New-Object System.Drawing.PointF $subX, $textY), $sfGeneric)
}

$pillY = 354
$pillH = 44
Draw-FeaturePill $g 72  $pillY 212 $pillH ([System.Drawing.Color]::FromArgb(255, 245, 158, 11)) "Fast" "(Loads In < 1ms)"
Draw-FeaturePill $g 298 $pillY 224 $pillH ([System.Drawing.Color]::FromArgb(255, 99, 102, 241)) "Smart ML" "(Self-Hosted)"
Draw-FeaturePill $g 536 $pillY 226 $pillH ([System.Drawing.Color]::FromArgb(255, 16, 185, 129)) "Layouts" "(Grid & Horizontal)"

# ==========================================================
# RIGHT SECTION: REAL WORDPRESS FRONTEND OUTPUT
# CONTAINER 1: "Read next" (Contextual Related Grid)
# CONTAINER 2: "Recommended for you" (Personalized List)
# ==========================================================
$rX = 780
$rW = 700

# User's exact real featured images uploaded in WordPress
$imgWorkspacePath = "D:\laragon\www\wordpress07\wp-content\uploads\2026\11\image-2.png"
$imgSunsetPath    = "D:\laragon\www\wordpress07\wp-content\uploads\2026\11\image-1.png"
$imgMorningPath   = "D:\laragon\www\wordpress07\wp-content\uploads\2026\11\image-3.png"
$imgChickenPath   = "D:\laragon\www\wordpress07\wp-content\uploads\2026\11\image-4.png"

$imgWorkspace = [System.Drawing.Image]::FromFile($imgWorkspacePath)
$imgSunset    = [System.Drawing.Image]::FromFile($imgSunsetPath)
$imgMorning   = [System.Drawing.Image]::FromFile($imgMorningPath)
$imgChicken   = [System.Drawing.Image]::FromFile($imgChickenPath)

# ----------------------------------------------------------
# CONTAINER 1: "Read next" (GRID CARDS LAYOUT)
# ----------------------------------------------------------
$box1Y = 32
$box1H = 228

# Soft Box Shadow
for ($i = 12; $i -ge 2; $i -= 2) {
    $alpha = [int](16 / $i)
    $sRect = New-Object System.Drawing.RectangleF ($rX - $i/2), ($box1Y + $i), ($rW + $i), $box1H
    $sPath = Create-RoundedRectPath $sRect 12
    $g.FillPath((New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb($alpha, 15, 23, 42))), $sPath)
}

$box1Rect = New-Object System.Drawing.RectangleF $rX, $box1Y, $rW, $box1H
$box1Path = Create-RoundedRectPath $box1Rect 12
$g.FillPath($bWhite, $box1Path)
$g.DrawPath($pBorder, $box1Path)

# Section heading: "Read next"
$g.DrawString("Read next", $fSectionHeading, $bDark, ($rX + 18), ($box1Y + 14))

# Subtle carousel pagination dots on the right edge indicating further articles
$dotR = $rX + $rW - 60
$dotY = $box1Y + 23
$bActiveDot = New-Object System.Drawing.SolidBrush $cIndigo
$bInactiveDot = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(255, 203, 213, 225))
$g.FillEllipse($bActiveDot, $dotR, $dotY, 6, 6)
$g.FillEllipse($bInactiveDot, ($dotR + 12), $dotY, 6, 6)
$g.FillEllipse($bInactiveDot, ($dotR + 24), $dotY, 6, 6)

# Render 3 Real Grid Cards side-by-side
$gcW = 214
$gcH = 168
$gcY = $box1Y + 46

function Draw-RealGridCard($gfx, $x, $y, $w, $h, $img, $title, $date) {
    $cardRect = New-Object System.Drawing.RectangleF $x, $y, $w, $h
    $cardPath = Create-RoundedRectPath $cardRect 8
    
    $gfx.FillPath((New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(255, 252, 252, 253))), $cardPath)
    $gfx.DrawPath($pCardBorder, $cardPath)

    # Top thumbnail image (full card width with 6px inset)
    $tRect = New-Object System.Drawing.RectangleF ($x + 6), ($y + 6), ($w - 12), 86
    Draw-CoverImage $gfx $img $tRect 6

    # Title below image
    $titleRect = New-Object System.Drawing.RectangleF ($x + 8), ($y + 98), ($w - 16), 46
    $sfTitle = New-Object System.Drawing.StringFormat
    $sfTitle.Trimming = [System.Drawing.StringTrimming]::EllipsisWord
    $gfx.DrawString($title, $fCardTitleGrid, $bDark, $titleRect, $sfTitle)

    # Date below title
    $gfx.DrawString($date, $fCardDate, $bDate, ($x + 8), ($y + 146))
}

Draw-RealGridCard $g ($rX + 16) $gcY $gcW $gcH $imgWorkspace "Weekend Reset: Declutter Your Digital Workspace" "- November 18, 2026"
Draw-RealGridCard $g ($rX + 243) $gcY $gcW $gcH $imgSunset "5 Essential Tips for Better Smartphone Photos" "- November 18, 2026"
Draw-RealGridCard $g ($rX + 470) $gcY $gcW $gcH $imgMorning "Morning Productivity Habits That Actually Stick" "- November 18, 2026"

# ----------------------------------------------------------
# CONTAINER 2: "Recommended for you" (HORIZONTAL LIST LAYOUT)
# Thumbnail on the RIGHT side, title and date on the LEFT!
# ----------------------------------------------------------
$box2Y = 274
$box2H = 192

# Soft Box Shadow
for ($i = 12; $i -ge 2; $i -= 2) {
    $alpha = [int](16 / $i)
    $sRect = New-Object System.Drawing.RectangleF ($rX - $i/2), ($box2Y + $i), ($rW + $i), $box2H
    $sPath = Create-RoundedRectPath $sRect 12
    $g.FillPath((New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb($alpha, 15, 23, 42))), $sPath)
}

$box2Rect = New-Object System.Drawing.RectangleF $rX, $box2Y, $rW, $box2H
$box2Path = Create-RoundedRectPath $box2Rect 12
$g.FillPath($bWhite, $box2Path)
$g.DrawPath($pBorder, $box2Path)

# Section heading: "Recommended for you"
$g.DrawString("Recommended for you", $fSectionHeading, $bDark, ($rX + 18), ($box2Y + 14))

# Subtle "+12 more stories" link on the right edge indicating deep personalized library
$recMoreText = "+ 12 more recommendations"
$g.DrawString($recMoreText, $fMicro, (New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(255, 99, 102, 241))), (New-Object System.Drawing.RectangleF ($rX + $rW - 190), ($box2Y + 18), 170, 16), $sfRight)

# Render 2 Real List Rows (featuring distinct stories!)
function Draw-RealListRow($gfx, $x, $y, $w, $h, $img, $title, $date) {
    $rowRect = New-Object System.Drawing.RectangleF $x, $y, $w, $h
    $rowPath = Create-RoundedRectPath $rowRect 8
    
    $gfx.FillPath((New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(255, 252, 252, 253))), $rowPath)
    $gfx.DrawPath($pCardBorder, $rowPath)

    # Title on LEFT
    $titleRect = New-Object System.Drawing.RectangleF ($x + 14), ($y + 12), ($w - 150), 24
    $sfTitle = New-Object System.Drawing.StringFormat
    $sfTitle.Trimming = [System.Drawing.StringTrimming]::EllipsisWord
    $gfx.DrawString($title, $fCardTitleList, $bDark, $titleRect, $sfTitle)

    # Date below title on LEFT
    $gfx.DrawString($date, $fCardDate, $bDate, ($x + 14), ($y + 38))

    # Real thumbnail image on RIGHT (exactly like user's plugin screenshot!)
    $thumbW = 94
    $thumbH = 54
    $thumbX = $x + $w - $thumbW - 8
    $thumbY = $y + (($h - $thumbH) / 2)
    $tRect = New-Object System.Drawing.RectangleF $thumbX, $thumbY, $thumbW, $thumbH
    Draw-CoverImage $gfx $img $tRect 6
}

$lrW = $rW - 32
$lrH = 62
# Distinct stories in Recommended for you: One-pan chicken and Weekend Reset
Draw-RealListRow $g ($rX + 16) ($box2Y + 46) $lrW $lrH $imgChicken "Quick One-Pan Garlic Herb Chicken & Veggies" "- November 18, 2026"
Draw-RealListRow $g ($rX + 16) ($box2Y + 116) $lrW $lrH $imgWorkspace "Weekend Reset: Declutter Your Digital Workspace" "- November 18, 2026"

# Cleanup loaded images
$imgWorkspace.Dispose()
$imgSunset.Dispose()
$imgMorning.Dispose()
$imgChicken.Dispose()

# ==========================================================
# EXPORT IMAGES (RETINA 1544x500 & STANDARD 772x250)
# ==========================================================
$banner2xPath = "D:\laragon\www\wordpress07\wp-content\plugins\mlpicks\assets\banner-1544x500.png"
$bmp.Save($banner2xPath, [System.Drawing.Imaging.ImageFormat]::Png)

$bmp1x = New-Object System.Drawing.Bitmap 772, 250, ([System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
$g1x = [System.Drawing.Graphics]::FromImage($bmp1x)
$g1x.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
$g1x.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::HighQuality
$g1x.PixelOffsetMode = [System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
$g1x.DrawImage($bmp, 0, 0, 772, 250)

$banner1xPath = "D:\laragon\www\wordpress07\wp-content\plugins\mlpicks\assets\banner-772x250.png"
$bmp1x.Save($banner1xPath, [System.Drawing.Imaging.ImageFormat]::Png)

# Also copy to brain artifact folder for instant preview
$artifact2x = "C:\Users\GENUINE COMPUTER\.gemini\antigravity\brain\3cce3b15-f741-4f48-8279-af103314702d\banner-1544x500.png"
$artifact1x = "C:\Users\GENUINE COMPUTER\.gemini\antigravity\brain\3cce3b15-f741-4f48-8279-af103314702d\banner-772x250.png"
Copy-Item -Path $banner2xPath -Destination $artifact2x -Force
Copy-Item -Path $banner1xPath -Destination $artifact1x -Force

$g1x.Dispose()
$bmp1x.Dispose()
$g.Dispose()
$bmp.Dispose()

Write-Output "SUCCESS: Banner updated with 'Read next' and 'Recommended for you' headings + discovery cues!"
