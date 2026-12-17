# The light copy of a profile photo (core/Thumb.php runs it): at most -Size px on the long side.
# Transparent (a pixel of the edge or a sample not opaque) -> <Out>.png, else <Out>.jpg (quality 85). Prints the file made.
param([string]$In, [string]$Out, [int]$Size = 320)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Drawing
$src = [System.Drawing.Image]::FromFile($In)
try {
  $scale = [Math]::Min(1.0, $Size / [Math]::Max($src.Width, $src.Height))
  $w = [Math]::Max(1, [int][Math]::Round($src.Width * $scale))
  $h = [Math]::Max(1, [int][Math]::Round($src.Height * $scale))
  $bmp = New-Object System.Drawing.Bitmap $w, $h, ([System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
  $g = [System.Drawing.Graphics]::FromImage($bmp)
  $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
  $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::HighQuality
  $g.PixelOffsetMode = [System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
  $g.CompositingQuality = [System.Drawing.Drawing2D.CompositingQuality]::HighQuality
  $attr = New-Object System.Drawing.Imaging.ImageAttributes
  $attr.SetWrapMode([System.Drawing.Drawing2D.WrapMode]::TileFlipXY)
  $g.DrawImage($src, (New-Object System.Drawing.Rectangle 0, 0, $w, $h), 0, 0, $src.Width, $src.Height, [System.Drawing.GraphicsUnit]::Pixel, $attr)
  $g.Dispose()
  $alpha = $false
  for ($i = 0; $i -lt 9 -and -not $alpha; $i++) {
    for ($j = 0; $j -lt 9; $j++) {
      if ($bmp.GetPixel([int](($w - 1) * $i / 8), [int](($h - 1) * $j / 8)).A -lt 250) { $alpha = $true; break }
    }
  }
  if ($alpha) {
    $file = "$Out.png"
    $bmp.Save($file, [System.Drawing.Imaging.ImageFormat]::Png)
  } else {
    $file = "$Out.jpg"
    $codec = [System.Drawing.Imaging.ImageCodecInfo]::GetImageEncoders() | Where-Object { $_.MimeType -eq 'image/jpeg' }
    $params = New-Object System.Drawing.Imaging.EncoderParameters 1
    $params.Param[0] = New-Object System.Drawing.Imaging.EncoderParameter ([System.Drawing.Imaging.Encoder]::Quality), ([long]85)
    $bmp.Save($file, $codec, $params)
  }
  $bmp.Dispose()
  Write-Output $file
} finally {
  $src.Dispose()
}
